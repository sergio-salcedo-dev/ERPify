# Database Best Practices

## General Practices
- Use parameterized queries/prepared statements to prevent SQL injection
- Use transactions for operations that must succeed or fail together
- Index frequently queried columns
- Normalize database structure appropriately
- Use meaningful table and column names

## PostgreSQL Specific
- Use PostgreSQL-specific features when beneficial (JSONB, arrays, etc.)
- Use appropriate data types (avoid TEXT for everything)
- Use constraints (NOT NULL, UNIQUE, FOREIGN KEY) appropriately
- Use migrations for schema changes
- Never modify production database directly

## Query Optimization
- Avoid N+1 query problems
- Use JOINs instead of multiple queries when possible
- Use EXPLAIN ANALYZE to understand query performance
- Index foreign keys and frequently filtered columns
- Avoid SELECT * - specify needed columns

## Data Integrity
- Use database constraints to enforce data integrity
- Validate data at both application and database level
- Handle database errors gracefully
- Use appropriate isolation levels for transactions

## Case- and accent-insensitive text (names, trade names)

A human-typed text that is matched or deduplicated ignoring case and accents is stored twice: as typed, for
display, and folded by `NormalizedText` (`Shared/Kernel/Domain/ValueObject`) into a `<field>Normalized`
twin that the queries read. The fold is ICU transliteration in PHP, one rule for the write side and the
search side (`NormalizedTextFieldNormalizer`).

- **Uniqueness → the twin is `UNIQUE`, `COLLATE "C"`** (`bank.name_normalized`). A code whose canonical form is
  upper-case ASCII has no twin: it is stored canonical (`NormalizedText::toAsciiUpper()`, `bank.short_name`).
- **A person's name is never unique** — two holders, customers or workers can share one. Its twin is plain
  `TEXT DEFAULT ''` (folding can lengthen a name; the default keeps an older image's `INSERT` working), and the
  search field is mapped to the twin with the normalizer. `bank_account.holder_name_normalized` is the worked example.
- **A trigram index only where no policy holds the table.** `contains` is `LIKE '%term%'`, which no B-tree serves and a
  GIN trigram index does, but never behind row-level security
  (see *A trigram index serves nobody behind a policy*, below). On a table with no policy declare it as `#[ORM\Index]`
  under a name ending in `_trgm` and build it in the migration as `USING gin (<col> gin_trgm_ops)`; DBAL models neither.
- **The twin is classified like its field.** A twin of a `#[PersonalData]` field is `#[PersonalData]`: the
  change capture diffs every mapped column and seals only classified ones, so an unclassified twin writes
  the person's name to `audit_log` in clear.
- **Every twin grows the audit change diff, and that diff is bounded.** An update seals the old and the new
  value of each changed field, twin included, and `AuditLogEntry::MAX_METADATA_BYTES` (16 KiB) refuses the
  whole write past it. A 255-character field with its twin adds about 1.4 KB, so an aggregate with several
  folded fields checks its worst-case update against the bound. Folding expands too: `ﷺ` (U+FDFA) folds to
  19 characters, so 255 of them in `bank_account.holder_name` plus an alias change exceed it. Such an input
  fails its write, which persists nothing, rather than being bounded at the field: no real name approaches it.
- **Not the `unaccent` extension, not a nondeterministic ICU collation.** `unaccent` leaves Cyrillic and
  Greek untransliterated and is `STABLE`, so it reaches an index only through an `IMMUTABLE` wrapper that
  breaks silently when its rules file changes. A nondeterministic collation makes `UNIQUE` work on the
  display column, but `LIKE` over it uses no index and it cannot serve the byte-ordered keyset sort. Either
  would also split the fold between PHP and SQL. The price of folding in PHP is that a writer bypassing the
  aggregate — an older image, a raw-SQL seed — leaves the twin at `''`, unmatched until the row's next edit
  that is not a no-op. `unaccent` is the right tool only for full-text search
  (`tsvector`, chained before `spanish_stem`), which nothing here does yet.

Gates: `NormalizedTwinPersonalDataGateTest` (every `*Normalized` column is classified like its field) and
`TrigramIndexSchemaFunctionalTest` (every `*_trgm` index the mapping names is GIN `gin_trgm_ops` in the
migrated database, and the reverse). Neither proves that a `contains` field reads an indexed twin.

## Deletion policy (hard delete by default)
- **Hard delete (`DELETE`) is the default.** GDPR's right to erasure (Art. 17) must always be
  satisfiable: any row that may carry personal data (uploads, free text, contact details) must be
  physically removable. A soft delete keeps the bytes and silently breaks that guarantee — which is why
  `bank_account`, whose holder name and IBAN are personal data, is physically deleted and carries no
  `deleted_at` column.
- **Model business lifecycle as explicit domain state, not as soft delete.** "Archived",
  "deactivated", "cancelled" are domain concepts with their own invariants and behavior — put them
  on the aggregate as a status, not in a generic `deleted_at` flag.
- **Soft delete is not an audit trail.** History is covered by the domain-event audit table — see
  [`../architecture-api.md`](../architecture-api.md).
- **Soft delete is allowed only when ALL of these hold** (justify it in the PR description):
  1. A legal/accounting retention duty applies to the row itself, and the audit table cannot satisfy it.
  2. The row holds no personal data — or a scheduled purge job enforces a bounded retention window.
  3. The `deleted_at IS NULL` filter is explicit in every repository query — no global/magic ORM filters.
  4. Unique constraints account for it (PostgreSQL partial unique indexes: `… WHERE deleted_at IS NULL`).
- **`audit_log` is a justified retention exception — append-only + scheduled prune, not soft delete.**
  The operational audit trail (`Shared/Audit`, raw DBAL) takes no `UPDATE`/`DELETE` on the write path; it
  admits a **closed set of three first-class mutation policies** (ADR
  [`audit-activity-log.md`](../adr/audit-activity-log.md), D4). The first is the **retention prune** — its
  *only* sanctioned `DELETE`: a daily Symfony Scheduler job (`AuditLogPruner`, on the
  `scheduler_audit_maintenance` transport) with **differentiated per-level windows** (`security` kept
  longer than `activity`, `AuditRetentionPolicy` enforcing `security > activity`), deleting in `id`-keyed
  batches under a Postgres advisory lock so a sweep neither holds a long lock nor races a second worker.
  **The window is not the whole predicate: the prune also exempts the trail's own proof that it executed
  an erasure** (`AuditErasureEvidence::ACTIONS`, carried as data on every `AuditRetentionThreshold` and
  bound inside the batching `SELECT`). The rule behind it is *evidence may not expire before the thing it
  attests*: the `dek_keystore` tombstone a `GDPR_SUBJECT_ERASED` row answers for is kept for ever on
  purpose, and the reconciler anti-joins the two with no date bound — so letting the evidence age out makes
  that pair unsatisfiable and turns every crypto-shredded subject into a permanent reported divergence. The
  exemption keys on `action`, never on `level`, because `action` is what the detective control reads:
  discriminating by different columns is how the two would drift apart in silence.
  Two tombstones are outside that pair by construction: `destroy_reason = 'aborted-upload'` (a write that never
  completed erased nothing) and any `Document:` scope (the document's own rows reconcile it); every other
  destroyed key still answers to an evidence row.
  The row carries PII (`actor_id`, `ip`, `user_agent`), so the bounded window is also GDPR data
  minimisation — **and on an exempt row it still bounds two of the three.** The prune keeps such a row and
  its `actor_id` for ever, because the attribution is what the evidence is for, and in the same run, under the
  same advisory lock, sets its `ip` and `user_agent` to `NULL` once it is past the threshold of **its own
  level** — the `AuditRetentionThreshold` the `DELETE` applies there, never a fixed number of days. `NULL`,
  never the `[REDACTED]` sentinel, because retention is not an erasure axis; it never rewrites a row an
  erasure pass already redacted (`actor_erased = FALSE` for the actor pass, `NOT (actor_type = 'anonymous' AND
  resource_erased)` for the resource pass, the only rows that one writes the sentinel on); and it takes its rows
  `ORDER BY id … FOR UPDATE` — the order the `DELETE` and the actor pass impose on themselves, and that
  `DbalAuditSubjectRowLock` imposes on the resource pass on the paths that take it — with no `LIMIT`, since
  after its level's `DELETE` only exempt rows are past the threshold. The levels run in `AuditLevel::cases()`
  order, so a level whose statement keeps failing stops the `DELETE` and the clear of every later level
  until it is fixed. Inside the window the only removal path is the actor-axis erasure below, which matches on
  `actor_id`: the *identity* route to it is **refused while the subject carries `ADMIN`**, so it needs a
  demotion by a second active administrator (a self-targeted role change is refused, 409
  `self-role-change-forbidden`), while the `audit:gdpr:erase` command carries no role check. The CLI paths
  write `ip` and `user_agent` null on the rows they mint, running off-request as `system`.
  Outright erasure is the second policy — the `audit:gdpr:erase` command's in-place
  anonymising `UPDATE` (`actor_id` → a fresh random UUID per subject; `ip`/`user_agent` → `[REDACTED]`),
  never row deletion. The third is the resource axis, which pseudonymises `resource_id` and — only where
  `actor_type = anonymous`, the one case where the row records no discriminant for whose address it holds —
  writes the same `[REDACTED]` sentinel over `ip`/`user_agent`. Two mutation paths sharing one normative
  sentinel, not two redaction policies. The sentinel is reserved to them: capture rewrites a client-sent value
  equal to it as `[client-supplied] <value>` (`AuditRedaction::neutraliseCaptured()`), so a row that still
  holds the bare literal from a client predates that rewrite, and the erasure flags are what attribute it.

- **`document_custody` is a retention exception of its own — never pruned, and rewritten by exactly one statement.**
  The Documents custody log (`Documents/Document`, a `readOnly` ORM entity) is the conservation record of an
  evidence-class binary, so unlike `audit_log` it has **no retention prune at all**: a row is never deleted,
  its foreign key to `document` has no cascade, and a document is erased by changing its state, never by
  removing a row. Its single sanctioned mutation is the analogue of `audit_log`'s actor axis: a person's
  erasure rewrites `actor_id` (and `document.uploader_id`) to one constant nil-UUID marker — never a per-subject
  pseudonym, which would be the stable identifier the erasure exists to end — in an `UPDATE … WHERE id IN
  (SELECT id … ORDER BY id FOR UPDATE)` that carries no state filter. That set is closed by a source gate
  (`make php.lint.document-custody`), not by the database: no role separation, `GRANT` or trigger backs it.
  Decision and cost: [`../adr/documents-custody-log.md`](../adr/documents-custody-log.md) D3.

## Identifiers (UUID v7, app-assigned)
- **All entity ids are UUID v7**, generated in the application layer (`Uuid::generate()` (`Shared/Uuid/Domain`)
  on the API; the `uuidV7()` helper on the PWA). v7 keeps ids time-ordered for index locality and lets
  the whole stack — PKs, domain-event `aggregate_id`, correlation ids — share one version.
- **The application owns the id; Doctrine must not generate or overwrite it.** Entities using the shared
  `Identifiable` trait are mapped as a Doctrine *assigned* identifier: `#[ORM\Id]` + `#[ORM\Column]` with
  **no** `#[ORM\GeneratedValue]` / `CustomIdGenerator`. Re-adding a generator re-introduces the
  create-event id mismatch (Doctrine mints a divergent PK at flush) — pinned by
  `tests/Functional/Doctrine/IdentifiableAssignedIdentifierTest`.
- **Assign the id before persist.** Every `Identifiable` user (aggregates and the `StoredDomainEvent`
  audit row) must set its id prior to `persist()`/flush; a null id is a bug, not a Doctrine cue.
- Validate inbound ids as UUIDs (`#[Assert\Uuid(strict: true)]`) — version-agnostic, so v7 passes.

## Persistence mechanism (ORM-mapped entity vs raw-DBAL table)

The persistence mechanism is chosen **per aggregate / per table**, not globally — see the criteria
table in [`../adr/bank-bankaccount-modeling.md`](../adr/bank-bankaccount-modeling.md). Two mechanisms
coexist; pick by what the row *is*:

- **Business aggregate → Doctrine ORM entity (the default).** A row whose **current state** you load,
  mutate and flush is an `#[ORM\Entity]` (e.g. `Bank`, `BankAccount`), persisted through the shared
  EntityManager. New aggregates use ORM — this is unchanged and remains the norm.
- **Append-only log / projection / counter / checkpoint → raw DBAL, no ORM entity.** `event_store`,
  `projection_checkpoint`, `bank_count` and `handled_domain_event` are read/written through the DBAL
  **`default`** `Connection` (so they join the aggregate's write transaction) and mapped by hand to
  readonly DTOs (`StoredEvent`) — never hydrated as managed objects. Full design:
  [`../adr/event-store-and-projections.md`](../adr/event-store-and-projections.md).
- **A per-aggregate custody log keyed by a computed sequence → a `readOnly` ORM entity beside its snapshot.**
  `document_custody` is inserted through the ORM in the snapshot's own transaction (`#[ORM\Entity(readOnly: true)]`,
  so no `UPDATE` is ever emitted) and has no association to cascade through. Its `seq` is `MAX + 1` read **under
  the lock on the parent row**, never a PostgreSQL sequence (a rollback would leave a gap); `UNIQUE (parent_id,
  seq)` is the second defence, its violation is classified by constraint **name** and re-runs the whole
  transaction, bounded. The foreign key to the parent has no cascade, and the one statement that ever rewrites a
  row is closed by `make php.lint.document-custody`. Rationale:
  [`../adr/documents-custody-log.md`](../adr/documents-custody-log.md).

**Why `event_store` and `audit_log` are deliberately *not* ORM entities** (an omission would be a bug; this is a
choice, and it is scoped to those two raw-DBAL logs — `document_custody` above is a `readOnly` entity because its
rows are inserted once beside a snapshot in the same unit of work and never replayed as a stream): an
append-only log is immutable, so the ORM's whole reason to exist — UnitOfWork change-tracking,
dirty-checking, the identity map — is dead weight over rows that never mutate; idempotent append needs
`INSERT … ON CONFLICT (event_id) DO NOTHING` (a Postgres upsert, awkward through the UnitOfWork); the
payload is opaque JSON with no per-event class to map; and replay must stream rows to lightweight DTOs,
not hydrate thousands of managed objects.

**Schema stays known to Doctrine via a `postGenerateSchema` listener, not a mapping.** Each raw-DBAL
table owns a `*SchemaListener` (`EventStoreSchemaListener`, `ProjectionCheckpointSchemaListener`,
`BankCountSchemaListener`, `HandledDomainEventSchemaListener`, `AuditLogSchemaListener`,
`KeystoreSchemaListener`) extending `Shared\Persistence\Infrastructure\InjectedTableSchemaListener`: the
subclass describes the table on a `Table::editor()`, and the base hands back a new schema through
`GenerateSchemaEventArgs::setSchema($schema->edit()->addTable(…)->create())` — the
DBAL 4.5 mutation API (`createTable`, `addColumn`, `addIndex`) is deprecated, and the suite fails on
deprecations — so `make db.diff` generates and keeps its migration. The ORM's own `SchemaTool` takes the same path
(`doctrine.orm.use_schema_editor_api: true`; ORM 3.8 deprecates the mutation one and ORM 4 removes it). These tables are deliberately
**absent** from the `config/packages/doctrine.yaml` ORM mappings — the schema tool sees them, the ORM
does not.

**`auto_mapping: false` is intentional — the mapping list is an allowlist of what the ORM owns.**
`config/packages/doctrine.yaml` declares each ORM tree by hand (`Backoffice`, `Iam`, `Organization`,
`SharedImages`); Doctrine does **not** auto-discover `#[ORM\Entity]` anywhere under `src/`. Two
reasons: the DDD layout scatters entities across contexts (there is no conventional `src/Entity` for
auto-mapping to find), and — the deciding one — keeping the list explicit makes *what Doctrine ORM
manages* a reviewable line in the diff instead of a side effect of an attribute appearing somewhere.

**A shared-kernel mapping names the capability module's entity directory, never `Erpify\Shared`.** The
first ORM entity under `src/Shared/` is mapped as `SharedImages`, pointed at
`src/Shared/Images/Domain/Entity` — one entry per capability that persists through the ORM, and the
`Domain/Entity` leaf rather than the module root, so it is also the directory
`config/services.yaml` already excludes from the container. A prefix covering the whole shared kernel
would restore `auto_mapping: true` over half the tree by another name, and would silently adopt the
capabilities that persist **without** the ORM on purpose — the crypto keystore, the event store, the
audit log — the moment anybody wrote an `#[ORM\Entity]` anywhere beneath it.
When an aggregate stops being ORM-persisted (as the domain-event log did when it became the raw-DBAL
`event_store`), its entity **and** its `doctrine.yaml` mapping are removed together — a mapping pointing
at an entity-less directory is dead config Doctrine rejects.

## Bounded-context data isolation (modular monolith)

ERPify is a **modular monolith on one physical PostgreSQL database**. The goal is
to **enforce context boundaries, not total isolation** — FKs and imports are not
bad *per se*; the defect is coupling to another context's **domain internals**.
The tool isn't the problem, the boundary it crosses is. Guiding principle:

> **Los contextos no pueden conocer las interioridades de otro, pero sí pueden
> referenciar sus identidades y reaccionar a sus eventos.** DDD no prohíbe
> dependencias; prohíbe el *conocimiento directo del dominio ajeno*.

Each context owns its tables under a schema or a strong naming convention
(`<context>_<table>`) and never reads/writes another's tables directly. Beyond
that, classify coupling in **three levels** — only Level 1 is review-blocking.
Complements the context map in [`../bounded-contexts.md`](../bounded-contexts.md)
and the data-modeling strategy in [`../product-roadmap.md`](../product-roadmap.md).

**🔴 Level 1 — prohibido (defecto que bloquea revisión):**

- **Cross-context domain import.** A file under `src/<Top>/<ContextA>/` importing
  `Erpify\<Top>\<ContextB>\Domain\…`, `…\Application\…`, or `…\Infrastructure\…`
  — i.e. knowing the foreign context's internals (a concrete adapter is as much
  an internal as the domain model). The **only** allowed seams are that context's
  **published Application service interface** and its **integration-event**
  classes.
- **Cross-context repository query.** Injecting/using another context's
  repository, or a `JOIN` across contexts in a hot query
  (`$leadRepository->find($project->leadId)` from Projects ❌). Foreign data
  comes from a published Application service or a **read model fed by events**.

**🟡 Level 2 — desaconsejado (soft rule; default = referencia por ID):**

- **Cross-context FK between two business contexts** (`project.lead_id →
  crm_lead.id`). Prefer a bare **UUID v7 column with no `FOREIGN KEY`**;
  integrity is upheld by events/policies/ACL. A genuine FK here is a warning to
  **justify in the PR**, not an automatic block — it avoids the "ERPIFY_CORE
  giant graph" where a CRM change breaks Projects.

**🟢 Level 3 — permitido:**

- **Shared kernel** — `Money`, `Uuid`, `Role`, `Permission` and the other value
  objects under `src/Shared/`. An FK toward a genuinely shared table is fine.
  **`User` is NOT one of them in this codebase**: it is the aggregate of the
  `Iam/Identity` bounded context, so a reference to it crosses a context and
  follows Level 2 — a bare UUID column, no `FOREIGN KEY`. No foreign key
  references `identity_user`, and `NoForeignKeyToAnIdentityFunctionalTest` asks
  the migrated schema.
- **ID-only references** across contexts (`project.leadId`) — no JOIN, no entity
  association, no foreign repository.
- **Integration via events** — `ProjectCreated → CRM updates its projection`.
  This is the canonical cross-context channel; Symfony **Messenger is the
  boundary enforcer**.
- **Read models** owned by the consumer, rebuilt from the emitter's events.

**Reading another context's data for a list — the published batch port.** When a context lists its own rows
and each row needs a few columns another context owns, it pages **its own table** and then asks the owner **once
per page** through a port the owner publishes: an Application-level interface plus a plain read DTO, implemented
by the owner over its own table in one `IN` statement, and consumed by a single use case (one seam in
`api/.bounded-context-allowlist`, mirrored in deptrac). Worked example: `Organization`'s member list pages
`membership` and calls `Iam\Identity\Application\Directory\IdentitySummaries::forIds()`. Three consequences
to state at the consumer: the list can only be sorted and filtered on the consumer's own columns; a row the
owner does not answer for is omitted, so a page may be shorter than its limit; and the port does no
authorization, so the consuming route carries the owner's permission. *Discarded (director under the owner's
delegation, 2026-12-24):* a DQL JOIN from the consumer's adapter onto the owner's entity — it is the Level 1
"JOIN across contexts" above, and from `Organization` to `Iam` it would also have closed a dependency cycle
(`Iam` already consumes `Organization`'s membership seams); and amending this rule to carve that JOIN out. The
Bank ↔ BankAccount JOIN ([`../adr/bank-bankaccount-modeling.md`](../adr/bank-bankaccount-modeling.md) D3) is
between two modules of ONE context and is not a precedent for crossing one.

**One shared EntityManager — the boundary is the domain model, not the EM.**
ERPify uses a **single `EntityManager`** (one DB, one EM): it simplifies
transactions, Messenger + outbox, and migrations. It is a *modular monolith*, not
microservices, so it is **not** split into multiple EntityManagers. The informal
phrase "don't share EntityManagers between contexts" is **not a Doctrine term**;
what it really means is **don't share domain models between contexts**. The
defect is not the shared EM — it is one context **importing, mutating and
persisting** another's entities:

```php
// ❌ Projects knows, mutates and persists a CRM entity
use Erpify\Frontoffice\Crm\Domain\Entity\Lead;   // cross-context import (Level 1)
$lead = $this->leadRepository->find($leadId);     // foreign repository (Level 1)
$lead->markAsConverted();                          // mutating another context's domain
```

Even with the same EntityManager, that breaks the boundary. The conversion is
done by **CRM reacting to an event** (`projects.project.created`), not by Projects.

**Doctrine relations — two options:**

- **Strict (default between business contexts):** no association — store the id
  and communicate via events.
  ```php
  class Project { private string $leadId; }        // ✅ reference by id
  ```
- **Pragmatic (only toward the Platform / shared kernel):** a controlled
  `#[ORM\ManyToOne]` is acceptable **only** toward the shared kernel proper
  (`src/Shared/`), because every context references that core. **Not toward a
  person:** `User` belongs to `Iam/Identity`, so it takes the strict form above.
  ```php
  class Membership {
      #[ORM\Column(type: Types::GUID)] private string $userId;  // ✅ id, no FK
  }
  ```
  A `#[ORM\ManyToOne]` toward **another business context's** entity
  (`Project → Lead`) is Level 2 — discouraged; prefer the id.

**Platform / shared kernel** = the special context every context may reference:
`Role`, `Permission`, `Money`, `Uuid` and the other value objects under
`src/Shared/`. An FK or a `ManyToOne` toward one of those is Level 3 (allowed);
a business context never gets that treatment — **and `User` is a business
context's aggregate, not platform.** Referencing a person is Level 2: an id
column with no foreign key.

That choice is what makes erasing a person a **distributed obligation** rather
than something the database cascades, which is why every persisted person id
must name the file that erases it in
[`../../api/.person-reference-policy`](../../api/.person-reference-policy),
enforced by `make php.lint.person-reference`. Reversing it — an
`ON DELETE CASCADE` toward `identity_user`, which would make an orphan
unrepresentable — was **raised and declined** (2026-08-01): schema-level coupling
across a context boundary buys referential integrity at the price of the
isolation the modular monolith rests on, and the erasure chain already owns the
guarantee explicitly.

Don't over-tighten: a dogmatic "zero coupling" gate freezes development, forces
needless data duplication, and fights the framework. Symfony gives the
structural base (PSR-4 autoload, service isolation, Messenger event boundary,
per-context Doctrine mapping) — the gate itself is custom (see below).

**Tenant scoping is orthogonal and also at query level.** Every tenant-owned table
carries `organization_id` and every query names it. Decisions:
[`../adr/tenancy-model.md`](../adr/tenancy-model.md). `Backoffice/Bank` is the worked example.

#### Scoping a context by organization

The recipe for a new module and for a new table of an existing one. All of it lands in the change that adds the table. For a
table with no rows yet, step 8 is only its last part: the column is `NOT NULL` from the start and there is nothing to fill.

1. **Row.** The factory takes the organization after the id (`Bank::create($id, $organizationId, …)`) and stores it in
   `private readonly string $organizationId`, guarded by `Uuid::ensure()`. No setter, no `ManyToOne`; the foreign key is
   added by a `postGenerateSchema` listener. On a table another listener adds, that one needs the higher `priority`.
2. **Use case.** It reads `TenantContext::organizationId()` and passes the value on. The port throws when there is none,
   so there is no `null` branch to write. The id never comes from a DTO, a route or a query string.
   A reference between two owned tables covers the organization too: `FOREIGN KEY (organization_id, bank_id) REFERENCES
   bank (organization_id, id)`, over a unique index on those two columns. **A foreign key is checked past every policy**,
   so one on the id alone accepts another organization's row. `InjectedForeignKeySchemaListener` takes the shared column.
   The use case still asks first whether the target is the organization's, because that is what answers as *absent*; the
   key is what holds when a writer forgets.
3. **Repository.** Every method takes `string $organizationId` as its first parameter and its query says
   `<alias>.organizationId = :organizationId`, a joined table of another owned entity included. `find()` and
   `findOneBy()` are not used: they load by id alone. Another organization's row is therefore *absent*, and the caller
   answers as it already does for an id that does not exist.
4. **Search.** The base query binds the organization, and `DoctrineSearchEngine` seals it in the cursor, so a cursor of
   one organization is an invalid cursor in another. A search never offers the organization as a filter.
5. **Uniques and indexes** are led by `organization_id`. A violation is recognised by constraint **name**
   (`ViolatedUniqueConstraint`), and the validator asks the same question the index does. A keyset index is
   `(organization_id, <sort column>, id)`.
6. **Events.** The aggregate extends its event from `OrganizationDomainEvent` and records it through
   `->ofOrganization($this->organizationId)`. A handler or a projector reads `$event->organizationId()` and never the
   context: a delivery or a rebuild has no request behind it. A use case that publishes for several aggregates does it in
   ascending aggregate id: the append locks each stream until the transaction ends, and two of them taking the same
   streams in opposite orders deadlock.
   **Realtime:** name the topics as `RealtimeTopic`s, publish with `RealtimePublisher` for the event's organization, and tag a
   `RealtimeFeed` with the permission that reads them: the authorize route passes its feed to `RealtimeSubscription`.
7. **Read models** carry the organization in their key, with its foreign key like any other owned table, and answer zero,
   not an error, for one with no row. The log outlives the organization, so whatever deletes one has to leave a rebuild
   able to run.
8. **Migration.** Add the column nullable, fill it from the only organization, refuse when there is not exactly one
   *and* there are rows, their events counted as rows, then `SET NOT NULL`. The column never has a database default,
   because a default is a guess at an owner. **`down()` refuses on the same condition as `up()`**, organizations counted
   and not owners: with a second organization that owns nothing it would pass, and `up()` could then never run again.
   Write each `ADD` and `SET NOT NULL` as a plain literal, never through `sprintf()`: `MigrationColumnDefaultGateTest`
   reads the literal, and refuses column DDL it cannot read. `event_store_organization_presence` is one closed `CHECK`:
   the aggregates it lists never name an organization and every other always does. An aggregate that is new needs no line
   when its events extend `OrganizationDomainEvent`; one whose events are nobody's, or that stops being so, needs a
   migration that rewrites the list, and until then the insert is refused. When an aggregate leaves the list, the same
   migration backfills its events and renumbers them per stream. A row no reader accepts must not get in: the log is
   projected in order, so **one such row stops the counts of every organization** until the owner of the database repairs it
   ([`deployment-guide.md`](../deployment-guide.md) § Repairing an event nobody can read).
   `EventStoreOrganizationConstraintFunctionalTest` compares the list with the event classes both ways. The column goes in
   `MigrationColumnDefaults::OWNER_COLUMNS`.
9. **Policy.** The same migration, after the column is filled, holds the table to the organization of the connection:

   ```sql
   ALTER TABLE <table> ENABLE ROW LEVEL SECURITY;
   ALTER TABLE <table> FORCE ROW LEVEL SECURITY;
   CREATE POLICY <table>_organization ON <table>
     USING (organization_id = (SELECT current_organization()))
     WITH CHECK (organization_id = (SELECT current_organization()));
   ```

   With no organization on the connection that answers no rows. When a caller *acts* on an absence, above all by deleting
   what no row accounts for, write `required_organization()` in both places instead: a row that is there is then `42501`
   and not "no such row". That protects against the workers of the previous image too, which run over the migrated schema
   until a deploy stops them and cannot be patched.

   One of these two and one per table: the gate compares the expression, and a second permissive policy is an `OR`. The
   subquery is what makes it run once per statement. Whatever a policy admits **beside** the organization's rows, in a
   second policy or after an `OR`, goes inside `NULLIF(…, false) IS NOT NULL`: bare, the planner divides the rows of an
   organization by the number of organizations and sorts them all to show a page (`RowSecurityEstimateGateTest`).
   `down()` drops the policy **before** the column, then `NO FORCE` and `DISABLE`. The table is created with its policy:
   no line of `api/.tenancy-table-policy` may leave it for later.

   **A row a request learns its organization from** (a session, an invitation, a membership) also gets a second policy,
   `<table>_proven_key … FOR SELECT USING (NULLIF(<column> = (SELECT proven_key()), false) IS NOT NULL)`, and the clause `read by proven key
   <column>: <reason>`. The adapter reads by it inside `RowSecurityOrganization::provenBy($id, …)`, each method listed in
   `TenantContextOwnershipGateTest`. It only reads: to lock, write or delete, read the row's `organization_id` that way,
   then do it inside `actingFor()` with the predicate in the statement, and **check again under the lock** what the first
   read decided. What touches all the rows of a person does it once per organization, in ascending order. The id is one
   the caller has proven: never one of the path, the query or the body, which goes in a statement that names the
   organization too (`MembershipRepository::includes()`). Each caller is listed in the same gate with where its id comes from.

   **A table some rows of which belong to nobody** (`image`: a person's avatar beside a company's logos) keeps the column
   nullable, writes `WITH CHECK (organization_id IS NOT DISTINCT FROM (SELECT current_organization()))`, and shows such a
   row by its key alone: `<table>_proven_key … FOR SELECT USING (NULLIF(organization_id IS NULL AND <column> = (SELECT
   proven_key()), false) IS NOT NULL)`, with the clause `with rows of nobody, shown by proven key <column>: <reason>`. The adapter inserts one
   inside `RowSecurityOrganization::actingForNobody()`, so an insert that forgot its organization in a request is refused.
   **Only that insert goes inside**: there an `UPDATE` of an organization's row changes nothing or is refused, so an ORM
   flush checks first that nothing else is waiting to be written (`DoctrineImageRepository`). Each caller is listed in
   `TenantContextOwnershipGateTest`.
   A **log that also holds rows of nobody** keeps the column nullable and says `held by policy` in that registry, whose gate
   holds the text of its policy (`Version20261229014252` is the worked example, with the condition `Version20261230120000` gave it). Its writer takes the organization from
   `current_organization()` in the statement and names no conflict target: `ON CONFLICT (id)` asks for the right to
   read the row, and a row of nobody is readable by nobody.
   A log whose erasure finds a person **through an index** needs one policy per command (`event_store`,
   `Version20261229075429`): with one policy for all, the organization's rows are in the same condition and the erasure
   reads them all. Prove the plan as the application **with an organization in context**; with nobody the difference does
   not show.
   Create no view without `security_invoker = true`, no materialized view and no `SECURITY DEFINER` function in `public`:
   they read as whoever created them, past every policy, and the gate refuses them.
10. **Work with no request behind it.** A use case for one organization needs that organization in `TenantContext`, and the
    connection follows it. Three entries put it there: the signed-in request, the `--organization` option of a command
    marked `#[TenantBound]`, and the stamp of a queued message, which carries the organization of whoever dispatched it.
    Code in `Application/` that acts for another organization, or for several in turn, wraps each one's use case in
    `OrganizationScope::within($organizationId, …)`, which moves the context and the connection together and restores
    what was there. The id comes from a row already read, never from the client, and each caller is a line of
    `TenantContextOwnershipGateTest`.

    `RowSecurityOrganization::actingFor($organizationId, …)` moves the **database's** setting and leaves `TenantContext`
    alone. It belongs in an `Infrastructure/` adapter, around statements that take the organization as an argument (a
    projector writing the row of an event's organization). **Never around a use case**: it would read the context for its
    predicate and find the policy on another organization, which is no rows and no error. Each method that calls it is
    listed in `TenantContextOwnershipGateTest`.

    **List every process that touches the table with nobody in context** (schedules, handlers, commands, projections, the
    erasure, the person-reference sources, the seed) before adding the policy: each one goes on running, reaches no row
    and reports success. Give each its organization or the sweep connection, and a test that it does its work as the
    runtime role. Only a sweep that must reach every
    organization in one statement takes the `sweep` connection, as a line of its own in `api/.tenant-bypass-allowlist`. A
    test of one commits what it plants, or plants it on that connection: it cannot see another's open transaction.

    **A sweep lists on one connection and writes on the other.** Its queue is one `SELECT` on `sweep` that answers each
    row with its organization; the write runs in `within()` for that organization, on the application's connection, and
    checks the state again in its own `WHERE`. Order the queue by due time, not by organization, and let a run set aside
    an organization whose items keep failing, or one company's broken rows stop everybody's (`SweepBudget`). The
    `sweep` connection sets `row_security = off`, so a role the policies hold gets `42501` and not an empty queue. Test
    it with nobody in context, a full queue of one organization ahead of another's single row
    (`DocumentSweepFairnessFunctionalTest`), rows of two organizations, and the connection made read-only
    (`DocumentSweepsAcrossOrganizationsFunctionalTest`).

    What a *request* must do to every organization (count a cap of the installation, clear a person's id) cannot use `sweep`:
    that process has no credential for it. `EachOrganization::sum()` repeats the statement under each one's policy in the
    caller's transaction.

    **The erasure of a person** has to reach every organization from a request, which has no sweep credential. Its adapter
    wraps its statements in `RowSecurityOrganization::reachingRowsNaming([$personId, $pseudonym], …)`, and the policy of the
    table has an arm for the rows that name them. A pass that a policy stops reports zero rows and no error, so its test
    plants the person in two organizations and in none, as the owner, and erases as the application.
11. **Tests.** `OwnerConnection::beside()` is another session and sees what is committed; inside a test's open transaction,
    read through the application's connection with the organization in context. A test that plants or reads rows of several organizations uses `OwnerConnection`. The repository's own test
    runs through `OwnerConnection::entityManagerBeside()`: as the application, the policy would hide a forgotten
    predicate and the test would pass. Repeat the plan test as the application, since the policy is part of the plan.
    An operation on an aggregate that is gone, an erasure above all, has no row to ask whose it was: ask the event log
    (`BankAccountHistory`), and answer another organization's id as one that never existed, which is an error and never
    "already done".
12. **Registries**, in the same pull request: the table in `api/.tenancy-table-policy`, each route with its clauses in
   `api/.tenant-isolation-policy`, each command, handler and schedule message in `api/.tenant-entry-points`, each rate
   limiter, cache and static in `api/.tenant-shared-state`, and the column in `api/.person-reference-policy`. None may say
   that something is isolated later: the parser refuses the words `unscoped`, `until`, `no policy` and `mt-<n>`, because an
   installation may already hold several organizations. A table that names an organization and that no policy holds says why:
   `<column> without a policy: <reason>`.

**A trigram index serves nobody behind a policy.** PostgreSQL evaluates the policy before any condition whose operator is
not leakproof, and `LIKE`, `ILIKE` and the trigram operators are not, so it never uses them to search an index: the index
costs every write and no reader of the application gets it. Do not create one on such a table, and drop the one it had in
the migration that adds the policy. Do not mark a built-in function `LEAKPROOF`, which vouches for it in every table of
the server, and do not go around the policy with a `SECURITY DEFINER` function, which the gate refuses.
`BankAccountListPlanFunctionalTest` builds the index and shows that the owner's plan reads it and the application's does
not. What serves instead:

- The keyset indexes led by the organization. A `contains` reads the organization's rows in the order of the page and
  stops when the page is full; one that matches nothing reads them all. Measured on `bank_account`, as `erpify_app`:

  | Accounts of one organization | A page with no match | One match | Without a filter |
  | --- | --- | --- | --- |
  | 10,000 | 2 ms | 2 ms | under 0.5 ms |
  | 50,000 | 10 ms | 11 ms | under 0.5 ms |
  | 100,000 | 35 ms | 46 ms | under 0.5 ms |
  | 200,000 | 127 to 195 ms | 61 ms | under 0.5 ms |
  | 1,000,000 | 2.1 to 2.4 s | 103 ms | under 0.5 ms |

- Where the column holds a short vocabulary, its distinct values first, through an index led by the organization, and then
  the rows by equality (`OrganizationActions`, on the audit trail).
- From about 200,000 rows in **one** organization, a table of its own with one row per trigram,
  `(organization_id, trigram, <id>)`, read by equality: equality is leakproof, so its index works behind the policy.

`make php.lint.tenancy` asks each source of a query, joined tables included, for a comparison of **its own** column with a
bound value, by alias, and refuses what it cannot read: name the entity and the table literally, never through a constant
or a variable, in `from()`, `join()` and a load. What it does not see, and the methods that are meant to cross
organizations, each a line with its reason, are in
[`../../api/.tenant-bypass-allowlist`](../../api/.tenant-bypass-allowlist).

> **Enforcement status:** a 3-level static gate is wired into `make php.quality`
> as `make php.lint.bounded-context` (PHPUnit gate that tokenizes imports —
> `api/tests/Unit/Gate/BoundedContextGateTest.php`). **Level 1**
> (cross-context `Domain\`/`Application\`/`Infrastructure\` import — including
> injecting a foreign repository) **fails** the build; imports are read via
> `token_get_all` so grouped/aliased/multiline `use` cannot evade it.
> `Erpify\Shared\…` is always importable, and genuinely published seams (a
> context's Application service interface, its integration-event classes) are
> declared in `api/.bounded-context-allowlist`. **Level 2** (a cross-context
> Doctrine FK whose `targetEntity` resolves to another business context) is
> printed as a non-blocking warning — justify it in the PR. **Level 3** is
> allowed. ID-only references are plain strings with no import and are invisible
> to the gate by construction; the gate enforces the import seam, not total
> runtime independence.
