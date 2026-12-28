---
title: 'mt-1: Tenancy ADR, tenant context, entry-point and table registries'
type: 'feature'
created: '2026-12-28'
status: 'in-review'
baseline_commit: 'd38199fb'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** the session names an organization and nothing reads it. A command, a worker or a schedule has no notion
of one, and nothing in the tree says which tables, commands and handlers will have to.

**Approach:** one port answers the organization of the unit of work and throws when there is none; a request, a
command and a message each get it from the server's own record of the act. Two registries classify every table and
every entry point, and a gate compares them with the schema and the code. No table changes: nothing is isolated yet.

## Decisions

The owner's eight answers (OQ-1 to OQ-8) and the design decisions, each with what it discards, are in
`docs/adr/tenancy-model.md` (D1 to D8 the owner's, D9 to D13 the design's). OQ-9 stays open and holds mt-16 and mt-17. None of the answers changes this
story: a platform operator has no organization in their session, so the port refuses them as it refuses anybody.

Taken here, below the ADR's level:

- **`#[TenantBound]` on the handler, not on the message.** Whether work needs an organization is a property of what it
  does; one event has handlers of both kinds.
- **`iam:invitation:create` is the one command that declares the option.** It proves the mechanism end to end. The
  other tenant-bound commands are owed to the story that makes them read it, so no command asks an operator for an
  organization it then ignores. This one does ignore it until mt-8, and its line says so.
- **`membership`'s `UNIQUE (user_id)` is declared global** with its reason rather than owed to mt-12: the table is
  scoped today, and the line goes stale by itself when the index does.
- **`Membership::$organizationId` became `readonly`**, which G1 asks of a scoped entity and nothing contradicted.
- **The table gate is a functional test inside a lint target**, so `php.lint.tenancy` depends on `db.test.prepare`.
- **A third, small gate pins who may choose the organization** (`TenantContextOwnershipGateTest`). It is not in the
  plan. It costs one file and closes what no behavioural test can: a second site opening the context from a header.

## Acceptance criteria and what proves each

| Criterion | Proof |
| --- | --- |
| The ADR records OQ-1 to OQ-8 with discarded alternatives, linked from D2 and the index | `docs/adr/tenancy-model.md`, `docs/adr/identity-invitation-lifecycle.md` D2, `docs/index.md` |
| A request acts for its session's organization; the next one without a session sees none | `TenantRequestScopeFunctionalTest::aRequestActsForItsSessionsOrganizationAndTheNextWithoutASessionForNone` |
| It closes on an exception too | `TenantRequestScopeFunctionalTest::aRequestThatEndsInAnErrorClosesItToo` |
| Nothing a client sends chooses it | `TenantRequestScopeFunctionalTest::nothingAClientSendsChoosesTheOrganization` |
| A command takes it from `--organization`, optional with one organization, required with two | `CommandTenantFunctionalTest`, `CommandTenantListenerTest` |
| Two messages of one worker, the second with no organization, do not share one | `TenantStampPropagationFunctionalTest::aMessageIsHandledUnderTheOrganizationThatPublishedItAndTheNextOneUnderNone`, `::twoMessagesOfOneWorkerRunDoNotShareAnOrganization` |
| A tenant-bound handler with no stamp fails to the failure transport | `TenantStampPropagationFunctionalTest::aTenantBoundHandlerThatReceivesNoStampSendsTheMessageToTheFailureQueueAtOnce` |
| A replay of a refused message keeps it, and the command or worker that replays it ends | `TenantlessReplayFunctionalTest` |
| A successful login acts for the member's organization, a failed one for none | `TenantSignInFunctionalTest` |
| The stamp survives a retry and a redelivery from `failed` | `TenantStampPropagationFunctionalTest`, `StampTenantMiddlewareTest::anEnvelopeThatAlreadyNamesAnOrganizationKeepsIt` |
| The 29 tables are classified (G1) | `TenancyTablePolicyGateTest`, `TenancyTableRulesGateTest` |
| 23 commands, 34 handlers and 28 schedule messages are classified (G4) | `TenantEntryPointGateTest`, `TenantEntryPointRulesGateTest` |
| `php.lint.tenancy` runs in `php.quality` and `php.quality.dry-run` | `make/php-quality.mk` |
| The organization id is in the logs and in Sentry | `TenantStampPropagationFunctionalTest::aRecordOfTheApplicationsOwnLoggerNamesTheOrganizationOfTheDelivery`, `OrganizationIdProcessorTest`, `SentryBeforeSendTest` |
| No table changes | no migration in the diff |

## Falsifications

Each was applied to the committed tree, or to the `<dbname>_test` schema, and reverted. Every one turned its gate red.

**G1, `TenancyTablePolicyGateTest`:** the line of a raw-DBAL table removed; a line for a dropped table; a table
created in the database; the suffix removed from `bank` (six complaints, one per missing thing); the suffix added to
`membership`; its global unique not declared; its column made nullable; its foreign key dropped; its index dropped; its
entity property made mutable; a `shared-log` column that is not there; `platform` with no reason; a line owed to a
story that does not exist.

**G4, `TenantEntryPointGateTest`:** a command's line removed; a line for a command that does not exist; a command
planted in `api/src`; `#[TenantBound]` removed from a handler called `stamp`; the attribute added to a `platform`
handler; the option removed from `iam:invitation:create`; a schedule message's line removed; a schedule message called
`tenant-bound`; `platform` with no reason; `tenant-bound` neither declared nor owed; a line owed to a missing story.

**Ownership, `TenantContextOwnershipGateTest`:** a planted class that opens the context from a header; the log
processor made to open it; a planted class that constructs the stamp.

**Behaviour:** the request, the command and the delivery each left open; an organization accepted from a header; a
stampless message left with the previous one's organization; the stamp or the refusal middleware removed from
`messenger.yaml`; the refusal made retryable; a redelivery restamped; the option left optional with two organizations;
the port answering an empty string instead of throwing.

**After the review:** a unique index with `INCLUDE (organization_id)` created on `membership`, red now and green under
the query it replaces; the stamp imported under an alias and built with `new (X::class)`; a `shared-log` column clause
with a note in it; `#[TenantBound]` on the handler of a tick, its registry line changed to agree; a replay refused as
unrecoverable (the four ways of replaying); the command's scope closed at priority 0; a command without the option that
leaves the context alone; the request listener moved ahead of the gate; an organization accepted from the path or the
body; the log processor writing nothing.

## Verification

Run on the review fixes with `main` (the dependency batch of 2026-12-28) merged:

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 7829 tests, 85222 assertions, 19 skipped |
| `make php.behat` | 0 | 772 scenarios, 7777 steps |
| `make -k php.quality.dry-run` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |

**Replays, measured** on the dev stack's Doctrine transports through the application's own bus, with two stampless
`BankCreatedDomainEvent` rows in `failed`. Before the fix `messenger:failed:retry` deleted them. After it,
`messenger:failed:retry <id> --force`, the same with no id, the interactive run answering `retry` and
`messenger:consume failed` each ended by themselves and left both rows, re-queued and hidden for 60 seconds.
`messenger:failed:status` reads an empty queue during that minute and lists both afterwards, aged from the last replay.

## Known limits, and where each is recorded

- A refused message takes its projection trigger with it, and a message queued before this release is refused after it:
  ADR D11 and Consequences, `docs/deployment-guide.md`.
- What no green proves about a classification, a query or a handler: the headers of the two registries.
- `api/.tenant-bypass-allowlist` is G2's and arrives with mt-3; G4's header says a `platform` entry point is not held
  to one yet.

- A replayed message is out of the backlog count and its alarm for one minute, and its age restarts: ADR D11.

## Where the review layers ran

On PR #1455 at `ed7c78c6`, the three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) and a separate
adversarial pass, each in a context that had not written the change. **No path was found that hands one organization's
data to another.** Their findings arrived merged, so they are listed by subject; all were applied, none refused.

| Finding | Outcome |
| --- | --- |
| A replay of a refused message destroyed it (all three layers) | Refused as recoverable on a replay; pinned; ADR D11, deployment guide |
| The command's organization closed before the listeners that report its end | Closes last, order pinned on the container's dispatcher |
| A command without the option kept whatever was in context | Enters with none; a nested command leaves its caller with none |
| A unique index that only `INCLUDE`s the organization passed G1 | The query reads key columns only |
| The ownership gate missed an alias and `new (X::class)` | Pins every file that names the stamp |
| A `shared-log` column clause with extra words was read as a note; a tick could reach a `#[TenantBound]` handler | Both refused by the gate |
| No proof that the container's logger carries the organization; no path or body case | Tests added |
| Three texts said a sign-in has no organization | Corrected: a successful login does; pinned |
| The condition for a second organization was stated four ways | One: G1, G3 and G4 empty, mt-11 after mt-5 to mt-10; ADR D12 |
| Credential routes with another session live; whose row an avatar is | Stated in ADR D10 and owed to mt-8 and mt-7 |
| The ADR gave the owner decisions the owner did not take | Moved to D13; mt-4's stop condition returns to the owner |
| Stale sentences in the roadmap, the bounded contexts, the SPEC, G4 and the cross-cutting notes | Corrected |

One measurement changed the first fix. Messenger's `FailedMessageProcessingMiddleware` renames the received transport
to the original one before the refusal runs, so a replay cannot be told from the last `ReceivedStamp`; the test rig
lacked that middleware and was green over a fix that still lost the message on the real bus. It has it now.
