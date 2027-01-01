# Deferred Work

### DW-1: PR #943 merged without the three review layers it owed — run a post-hoc pass over feafdddb

status: done 2026-09-24
origin: migrated from legacy ledger ("Deferred from: retiring the named review bot from the code-review rule (2026-09-19)"), 2026-09-24
archived: 2026-09-28

### DW-2: Lesson: #943's argument for skipping its own review was written by the same agent it governed

origin: migrated from legacy ledger ("Deferred from: retiring the named review bot from the code-review rule (2026-09-19)"), 2026-09-24
location: CLAUDE.md
reason: #943 was authored by an agent about a rule governing agents, and the argument for skipping its own review was written into its own body by that agent; nothing mechanical catches that shape — kept as the general lesson, not a detail of the PR.
status: done 2026-12-24
resolution: #1411 — root `CLAUDE.md`, "Code review": the author of a change never rules that it owes no review; only the owner waives one. The owner approved the sentence on 2026-12-24.

**The asymmetry is worth keeping, because it is the general lesson and not a detail of this PR.** #943 was authored by an agent, about a rule governing agents, and the argument for skipping its own review was written into its own body by that same agent. Nothing mechanical catches that shape.

### DW-3: Lesson: an open PR can merge mid-review, and the note recording it landed on a deleted branch

status: done 2026-09-24
origin: migrated from legacy ledger ("Deferred from: retiring the named review bot from the code-review rule (2026-09-19)"), 2026-09-24
archived: 2026-09-28

### DW-4: Reactivate-or-retire decision on the review bot is still the user's and unresolved

status: done 2026-09-28
origin: migrated from legacy ledger ("Deferred from: retiring the named review bot from the code-review rule (2026-09-19)"), 2026-09-24
archived: 2026-10-21

### DW-5: Context note: PR #929 (suite clock pin) merged with its three layers run — nothing left to do

status: done 2026-09-24
origin: migrated from legacy ledger ("Deferred from: retiring the named review bot from the code-review rule (2026-09-19)"), 2026-09-24
archived: 2026-09-28

### DW-6: Audit: entry.action and metadata.operation encode the same fact with nothing keeping them in agreement

status: done 2026-09-24
resolution: resolved by sweep bundle dw-audit-change-metadata-shape
resolution-undo: 83fdd0c39cf8bd1d2b727223562a30b0190f4386896a08a9d24f7158115f442b 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of PR #853 — audit write-operation snapshot header (2026-08-26)"), 2026-09-24
archived: 2026-09-28

### DW-7: Audit diff: unconditional render of Empty fields generalises a privacy argument made only for BankAccount.alias

origin: migrated from legacy ledger ("Deferred from: code review of PR #849 — campos vacíos y dirección inferida en el diff de auditoría (2026-08-26)"), 2026-09-24
location: pwa/src/context/backoffice/audit/infrastructure/ui/AuditChangeDiff.tsx (ChangeKind.Empty)
reason: AuditChangeDiff shows 'Not set' for any nullable #[PersonalData] field on any audited entity, while the product owner's argument only covered alias. Trigger: the first audited nullable #[PersonalData] field whose mere presence/absence is more sensitive — consider a per-field opt-out.
status: open

**(pwa/context/backoffice/audit — alcance de privacidad) El render incondicional de campos `Empty` es genérico a toda `AuditedEntity`, pero el argumento de privacidad que lo autorizó solo razonó sobre `BankAccount.alias`.** `AuditChangeDiff` muestra "Not set" para cualquier campo `#[PersonalData]` nullable nunca poblado, en cualquier entidad auditada — no solo `alias`, el único ejemplo con el que el product owner argumentó la decisión en el spec. Es un hecho forense deliberado y correcto para el caso motivador; lo que falta razonar es la generalización. Trigger: la primera entidad auditada con un campo `#[PersonalData]` nullable donde la mera presencia/ausencia sea más sensible que en `alias` — revisar si ese campo necesita un opt-out por campo en vez de la regla genérica. Ref: `pwa/src/context/backoffice/audit/infrastructure/ui/AuditChangeDiff.tsx` (`ChangeKind.Empty`), `_bmad-output/implementation-artifacts/spec-gh-413-campos-vacios-y-direccion-inferida.md`.

**Re-medido el 2026-10-24: sigue abierta, el trigger no ha saltado.**

- **Evidencia:** solo dos entidades implementan `AuditedEntity` (`Bank` y `BankAccount`), y `#[PersonalData]` solo aparece en `BankAccount`: `holderName` e `iban`, ambos `string`, y `alias`, `?string`. El único campo `#[PersonalData]` nullable de una entidad auditada sigue siendo `BankAccount.alias`, el mismo sobre el que razonó el product owner.
- **Condición de cierre:** el trigger de arriba, es decir, la primera entidad auditada con otro campo `#[PersonalData]` nullable.
- **Alcance de la evidencia:** lo medido es un `grep` de `implements AuditedEntity` y `#[PersonalData]` sobre `api/src`. No juzga si la presencia o ausencia de `alias` es sensible; eso lo decidió el product owner.

**Re-medido el 2026-12-24: sigue abierta, el trigger no ha saltado.**

- **Evidencia:** ya son tres las clases que implementan `AuditedEntity`: `Bank`, `BankAccount` y, desde #1309, `BankAccountEvidence`. `#[PersonalData]` aparece en `BankAccount` (`holderName`, `holderNameNormalized` e `iban`, los tres `string`, y `alias`, `?string`) y, desde #1311, en `BankAccountEvidence::$documentId`, que es `string` y no admite nulo. El único campo `#[PersonalData]` nullable de una entidad auditada sigue siendo `BankAccount.alias`.
- **Lo que sí cambió:** el universo creció en una entidad auditada con un campo personal. No dispara el trigger porque ese campo nunca está vacío, así que `ChangeKind.Empty` no se le aplica.
- **Alcance de la evidencia:** un `grep` de `implements AuditedEntity` y de `#[PersonalData]` sobre `api/src`, leyendo el tipo de cada propiedad marcada.

### DW-8: EventStoreSubjectAnonymiser::anonymise takes two consecutive strings; swapping them is a silent no-op

status: done 2026-09-28
resolution: resolved by sweep bundle dw-event-store-anonymiser-typed-args
resolution-undo: d72b63ce85460b3f51815097f28a5b37c80f0840e0f625e0762d17aa1f21b6b6 2026-09-28 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of g-5-ids-de-persona-fuera-del-event-store (2026-08-04)"), 2026-09-24
archived: 2026-10-21

### DW-9: D12's 'closed set of sanctioned mutations' is prose with half a gate — UPDATEs on event_store/audit_log are ungated

status: done 2026-09-24
resolution: resolved by sweep bundle dw-sanctioned-mutation-gate
resolution-undo: 6ceb7fb97093ce893838d60471c9b3ca85d52b3c9446bfd8b89cc312d387e409 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of g-5-ids-de-persona-fuera-del-event-store (2026-08-04)"), 2026-09-24
archived: 2026-09-28

### DW-10: ScheduleConsumption gate: compose.dev.yaml outside COMPOSE_FILES, so a dev-overlay command: is invisible

status: done 2026-09-24
resolution: resolved by sweep bundle dw-schedule-gate-dev-overlay
resolution-undo: cacf4b726cf8c87a9729aa42d7cfa36c84e944695a00b0988301d0ce7cfdc33f 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of g-3b-agendado-observable-reconciliador-referencias-borradas (2026-08-04)"), 2026-09-24
archived: 2026-09-28

### DW-11: ReconcileErasedSubjectReferences: nobody chunks below the 65535 bound-parameter ceiling

status: done 2026-09-24
resolution: resolved by sweep bundle dw-reconciler-scale-bounds
resolution-undo: 6033fe42be6e27d58bb581a1bfcf05a1707cf2ed0af97f1a8e9ac09e18008873 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of g-3b-agendado-observable-reconciliador-referencias-borradas (2026-08-04)"), 2026-09-24
archived: 2026-09-28

### DW-12: Six person-reference sources read their whole column with no LIMIT or keyset

status: done 2026-09-24
resolution: resolved by sweep bundle dw-reconciler-scale-bounds
resolution-undo: 6033fe42be6e27d58bb581a1bfcf05a1707cf2ed0af97f1a8e9ac09e18008873 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of g-3b-agendado-observable-reconciliador-referencias-borradas (2026-08-04)"), 2026-09-24
archived: 2026-09-28

### DW-13: Erasure-chain prose (command class docblock, setHelp(), controller) still ungated

status: done 2026-10-23
origin: migrated from legacy ledger ("Deferred from: code review of PR #618 — pase adversarial del eje de referencias a persona (2026-08-01)"), 2026-09-24
archived: 2026-10-24

### DW-14: event_store axis not covered by ReconcileErasedSubjectReferences — detective control missing, for measurable reasons

origin: migrated from legacy ledger ("Deferred from: G-5 — ids de persona fuera del `event_store` (2026-08-04)"), 2026-09-24
location: api/src/Shared/Event (event_store), api/.person-reference-policy
reason: Copying the audit_log resource-axis pattern fails: no registry-governed type discriminator and no resource_erased flag, so every correct erasure would report as divergence; adding the flag reopens D12. Trigger: event_store gains an erasure flag, or a person aggregate becomes truly event-sourced.
status: open

**(api/Shared/Event — control detective) El eje `event_store` NO entra en `ReconcileErasedSubjectReferences`, y la razón es medible, no un olvido.** El borrado preventivo está hecho; lo que falta es detectar una fila que se le escapara. Copiar el patrón del eje de recurso de `audit_log` **no funciona**, y le faltan las dos cosas que allí lo hacen significar algo: (1) un **discriminador de tipo gobernado por registro** — `DbalPersonResourceReferences` filtra `resource_type = 'User'` y ese vocabulario lo gobierna `.audit-resource-types`; en `event_store` un `SELECT DISTINCT aggregate_id` devuelve ids de banco, cuenta, invitación y token, ninguno resuelve a `identity_user`, y filtrar por `aggregate_type` es **enumerar**, la lista que ya falló dos veces; y (2) un flag **`resource_erased`**, sin el cual el pseudónimo que deja cada borrado **correcto** resuelve a ninguna identidad viva y el reconciliador **reportaría cada borrado que ha hecho como divergencia, para siempre**. Añadir ese flag es una columna nueva en un log append-only: schema listener + migración + camino de escritura + una **segunda** mutación sancionada, o sea reabrir D12.

**Además el hueco de «colaborador especial» tiene plaza única y declarada** (`api/.person-reference-policy`, bloque de puntos ciegos): un segundo eje sin entidad no se añade como fuente sin que el registro estrene antes un verbo para columnas sin entidad. Añadirlo a mano convertiría una excepción argumentada en un patrón.

**Y solo la mitad sería detectable.** El eje de `payload` es estructuralmente invisible a este control: preguntar «¿qué ids de persona guarda el payload?» exige saber bajo qué claves viajan —la enumeración que todo el diseño rechaza— y preguntar «¿qué UUID del payload no respalda ninguna identidad viva?» devuelve todo id de banco, invitación y organización. No hay tercera vía sin crosswalk, y D4 lo veta.

**Trigger:** el día que `event_store` gane un flag de borrado, o que un agregado-persona pase a ser event-sourced de verdad (el mismo trigger (a) que D12 ya declara). Un medio-control cuyo ruido de base es ~100 % deja de leerse, y un hueco nombrado es mejor que un control que nadie cree.

**Re-medido el 2026-10-23 (#1103): sigue abierta por diseño, con decisión del usuario.**

- **Evidencia:** `api/src/Shared/Event/Application/EventStore.php` solo expone `append` y `stream`. Ningún agregado-persona se rehidrata desde `event_store` y la tabla no tiene flag de borrado. El trigger de D12 no ha saltado.
- **Riesgo residual:** si el borrado preventivo deja escapar un id de persona en `event_store`, nadie lo detecta. Los proyectores lo leen en cada replay.
- **Condición de cierre:** el trigger de D12, es decir, un flag de borrado en `event_store` o un agregado-persona event-sourced de verdad.
- **Por qué no ahora:** añadir ese flag reabre D12.
- **Alcance de la evidencia:** que el trigger no haya saltado prueba solo que ese mecanismo no existe hoy. No prueba que no haya riesgo.
- **Lo que sí cambió:** #1103 indexa el predicado preventivo (DW-15) sin estrechar su alcance.

**Re-medido el 2026-12-24: sigue abierta por diseño, el trigger no ha saltado.**

- **Evidencia:** `EventStore` sigue exponiendo solo `append` y `stream`. Las columnas de `event_store` (`EventStoreSchemaListener`) son las doce de siempre, sin flag de borrado, y la única migración posterior a #1103 (`Version20261027120000`) añade dos `CHECK` sobre la forma de `payload` y `metadata`. Ningún agregado se rehidrata desde el log: `git grep` de `rehydrat`, `reconstitute`, `fromEvents` y `fromHistory` en `api/src` no encuentra ningún agregado reconstruido por eventos.
- **Alcance de la evidencia:** prueba que el mecanismo no existe hoy, no que no haya riesgo.

### DW-15: Erasure UPDATE on event_store is a sequential scan inside the erase transaction

status: done 2026-10-23
origin: migrated from legacy ledger ("Deferred from: G-5 — ids de persona fuera del `event_store` (2026-08-04)"), 2026-09-24
archived: 2026-10-24

### DW-16: event_store stream UNIQUE enforces nothing (NULL tenant_id, NULLS DISTINCT); promised optimistic concurrency does not exist

status: done 2026-09-29
resolution: resolved by sweep bundle dw-event-store-informative-version (#1035)
resolution-undo: e9c25f1139d58488497417fd599a52fe820e5c9fd72ca8394ff120b983635e09 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: G-4a — fuga de `PasswordResetCompleted` en los transportes Messenger (2026-07-30)"), 2026-09-24
archived: 2026-10-21

### DW-17: Shared/Images: storing bytes is not transactional while writing the reference is

origin: migrated from legacy ledger ("Deferred from: pase adversarial sobre el ADR de contrato de conservación (2026-07-29)"), 2026-09-24
location: Shared/Images (UploadImage; consumers Bank.logoImageId, User.avatarImageId)
reason: The upload side-effect and the consumer's reference write can leave an image without reference or a reference without bytes; the first consuming story must decide who writes the reference and in which transaction (outbox pattern available). Verified open 2026-08-31 — no consumer exists yet, which is its trigger.
status: done 2026-12-24
resolution: resolved by #1257 (ImageAttachment: bytes stored first, outside any transaction; then one transaction that locks the owner, writes the reference and queues the old image's release; a failed attach queues the new image's release from a second transaction unless the owner holds it); consumers #1266 (bank logo) and #1334 (user avatar). No orphan sweep, by decision; what can still strand bytes is PRODUCTION_SECURITY_CHECKLIST.md §7, Shared/Images item three.

Section note: Accepted as real but outside the conservation-contract ADR (docs/adr/images-vs-documents-conservation-contract.md): decisions for the first story that writes the port, not for the conceptual document.

**(Shared/Images — borde transaccional) Guardar los bytes no es transaccional; escribir la referencia sí.** `UploadImage` produce un `ImageId` con un efecto lateral en almacenamiento, y el agregado consumidor (`Bank.logoImageId`, `User.avatarImageId`) lo persiste dentro de una transacción. Si falla la segunda mitad queda una imagen sin referencia; en el orden inverso, una referencia sin bytes. El repo ya resolvió esta forma con el outbox (`wrapInTransaction(save+publish)`, gate `make php.lint.event-bus`). Es *la* decisión de la primera historia de consumo. **Verificado contra el árbol el 2026-08-31 (retro de la épica Shared/Images): sigue abierto — no existe consumidor, que es su disparador.** Lo que la épica sí fijó, y que la primera historia de consumo hereda en vez de redecidir: el BORRADO ya está ordenado bytes-primero, con el estado «fila presente + objeto ausente» enumerado y probado, y su señal de ciclo de vida viaja por el outbox con `retry_strategy` declarada. Lo que sigue sin dueño es la mitad de ALTA: quién escribe la referencia y en qué transacción.

### DW-18: docs/rules/architecture.md embeddable rule has no live instance

origin: migrated from legacy ledger ("Deferred from: removal of the image upload surface (2026-07-23)"), 2026-09-24
location: docs/rules/architecture.md
reason: The #[ORM\Embeddable] rule uses hypothetical examples and git grep finds none in api/src, against the repo's no-speculative-docs density. Decide when the first real embeddable appears: anchor the example in it, or retire the rule.
status: done 2026-12-24
resolution: closed by #1411 — `git grep 'ORM\\Embedd' -- api/src` still returns nothing, so the rule was retired rather than anchored: `docs/rules/architecture.md` no longer names embeddables in the passive-metadata exception (heading and text). No document sanctioned the pattern or linked the heading; the one other mention, `api/.person-reference-policy`, names `#[ORM\Embeddable]` as a blind spot of its own sweep and is unaffected.

**(docs/rules — ejemplo huérfano) La regla de embeddables no tiene ninguna instancia viva.** `docs/rules/architecture.md` describe el patrón `#[ORM\Embeddable]` con ejemplos hipotéticos: `git grep 'ORM\Embedd' -- api/src` no devuelve nada. La regla sigue siendo orientación legítima, pero contradice la densidad documental del repo (nada especulativo). Decidir al aparecer el primer embeddable real: anclar el ejemplo en él, o retirar la regla.

### DW-19: AuditWriteCaptureListener to-one association branch has no entity exercising it

origin: migrated from legacy ledger ("Deferred from: removal of the image upload surface (2026-07-23)"), 2026-09-24
location: api/src/Shared/Audit/Infrastructure/Persistence/AuditWriteCaptureListener.php:145-152
reason: The last to-one association in the app (Bank → Media) was removed, so the branch's test was retired while the code stays as general capability. Trigger: the first aggregate with a mapped association — restore the test.
status: done 2026-12-24
resolution: closed by #1411 — `AuditWriteCaptureToOneAssociationFunctionalTest` drives the registered `onFlush` listener through real flushes on Postgres with test-only mapped entities (a second entity manager on the application's connection and event manager, a mapping driver over `tests/Functional/Shared/Audit/Fixtures/ToOne` alone, temporary tables inside a rolled-back transaction; `make db.diff` stays empty). Pinned: the deletion snapshot records the referenced id, and `null` for an empty association; an insert records `[null, id]`; a re-point records both ids and a clearing `[id, null]`; the inverse side of a one-to-one is in no recorded state; exactly one change row per write. The review of this PR found three defects in the listener and they are fixed here: (1) on insert and update a to-one reached `AuditChangeDiff` as an object and was recorded as its class name, so a re-point read old == new; the listener now maps both sides through `referencedId()`; (2) the deletion snapshot included the inverse side of a one-to-one, which insert and update never carry; only associations the entity owns are recorded now; (3) a related entity without a single scalar identifier was recorded as `null`, indistinguishable from pointing at nothing; it is now a `LogicException` naming the entity and the association, with its own message when the related entity has no identifier yet at flush time, and a `Stringable` id is rendered as its string. A second pass added: an update that leaves the association alone records nothing for it; the refusal also holds on delete; and every row of a flush is captured before the first is written, so a refused flush leaves none.

**(api/Shared/Audit — cobertura) La rama de asociaciones to-one de `AuditWriteCaptureListener` se queda sin ninguna entidad que la ejercite.** `AuditWriteCaptureListener.php:145-152` snapshotea una asociación to-one como el id referenciado; su único fixture posible era el `ManyToOne` de `Bank` hacia `Media`, que era **la última asociación to-one de toda la aplicación** (la regla per-agregado referencia por id, no por grafo — ver [`../../docs/adr/bank-bankaccount-modeling.md`](../../docs/adr/bank-bankaccount-modeling.md)). El código se mantiene porque es capacidad general del listener, pero su test se retiró al quedarse sin sujeto. Trigger: al aparecer el primer agregado con una asociación mapeada, restaurar el test. Ref: `api/src/Shared/Audit/Infrastructure/Persistence/AuditWriteCaptureListener.php`.

### DW-20: Bulk session revocation publishes OtherSessionsRevoked/AllSessionsRevoked even when 0 rows are affected

status: done 2026-10-22
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-11, revisión fresca)"), 2026-09-24 — merged with ("Deferred from: code review of u-3-cambio-de-estado-suspend-deactivate (2026-07-18)")
archived: 2026-10-22

### DW-21: FindUserOrganizationId resolves the org with a non-deterministic findOneBy under multi-membership

status: done 2026-10-22
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-11, revisión fresca)"), 2026-09-24
archived: 2026-10-22

### DW-22: PWA collapses every non-401 /me failure (incl. 503) to 'unauthenticated'

status: done 2026-09-29
resolution: resolved by sweep bundle dw-pwa-me-503-to-maintenance (#1035)
resolution-undo: 1e34e2bec4d8fa80f5ba5ab6505a9700c856b8d10a86062670180f7c1dc50c0d 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-10)"), 2026-09-24
archived: 2026-10-21

### DW-23: MembershipNotFound mapped to SessionStoreUnavailable (503 store-unreachable)

status: done 2026-10-22
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-10)"), 2026-09-24
archived: 2026-10-22

### DW-24: Orphaned ACTIVE iam_session rows (post-commit correlation failure, re-login without revoke)

status: done 2026-09-29
resolution: resolved by sweep bundle dw-revoke-prior-session-on-relogin (#1035)
resolution-undo: dea7356760358eced66f116cc50b7f0295b0a1ea9d640115599edf4ea64806dd 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-10)"), 2026-09-24
archived: 2026-10-21

### DW-25: Two clocks per aggregate (injected Clock vs static SystemClock) — suite pin widened the divergence; open product-owner decision

status: done 2026-09-24
resolution: resolved by sweep bundle dw-suite-clock-seed-alignment
resolution-undo: 50bf58aed32c39a16719ba9d0928cafec956e63e0ca154fc6e26c8044b0f5547 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-10)"), 2026-09-24
archived: 2026-09-28

### DW-26: SessionAdmissionGate matcher (/api/) narrower than the firewall access_control (^/api)

status: done 2026-09-28
resolution: resolved by sweep bundle dw-api-boundary-single-definition
resolution-undo: 368d96dbce23e1bea2c3b29f624a92313cfa7cc5eabd008f64aec09b18ea97bd 2026-09-28 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of ii-7-session-lifecycle-registry-gate-failclosed (2026-07-10)"), 2026-09-24
archived: 2026-10-21

### DW-27: Keyset cursor base-query identity coupled to Doctrine's getDQL() formatting

origin: migrated from legacy ledger ("Deferred from: code review of rm-2-cierre-fingerprint-keyset-437 (2026-07-07)"), 2026-09-24
location: api/src/Shared/Search/Infrastructure/Persistence/Doctrine/DoctrineSearchEngine.php (baseQueryIdentity), api/src/Backoffice/Audit/Infrastructure/Persistence/Dbal/AuditTimelineKeysetSource.php (fingerprint)
reason: Byte-for-byte DQL determinism between mint and follow-up is an unguarded precondition; no trigger today (4 fixed-shape consumers). Risks: a consumer with auto-generated params or request-conditional JOIN/WHERE (spurious 422 on page 2), or a Doctrine upgrade re-minting all fingerprints. Hardening: a format-independent identity or a request-invariance guardrail.
status: done 2026-12-24
resolution: closed by #1411 with the guardrail, not a redesign — `KeysetBaseQueryRequestInvarianceGateTest` (functional: it boots a kernel, so it is filed under `tests/Functional/Shared/Persistence` and has no line in `api/.artifact-gate-placement`). Entry points are the classes under `api/src` taking `KeysetPaginator` (two), repositories are the classes taking an entry point (six); both sets are derived and must equal the ones the gate names. Each repository is driven through its real search method against Postgres with requests derived from its own field maps (every sortable field in both directions, every filterable field under every operator it admits, all filters at once) plus page size, mode, navigation direction, a cursor and a fresh scope id; the first text read off every builder it creates must be identical across them and free of positional placeholders. Fifteen plants, each seen red through the gate's own assertion and removed: a `WHERE` conditional on sort, on one sort field, on the cursor, on the limit; a `JOIN` conditional on filters, and on a second filter; a `WHERE` conditional on one field-operator pair; a `?1` parameter; a scope id inlined into the DQL; a constant auxiliary builder read before a request-dependent base; a conditional `WHERE` and a positional `?` on the DBAL audit base; a new holder of the engine; a new holder of `KeysetPaginator`; a repository dropped from the gate's list. In the first version of the gate the DBAL positional plant was red only because the driver refused to mix named and positional parameters; it is the gate's assertion now. Deriving the requests from the maps found a live defect, fixed here: sorting the user register by `status` answered 500, because `CursorPositionExtractor` could not reduce an enum-mapped sort key to a boundary value (`DoctrineUserSearchRepositoryTest::testKeysetCursorRoundTripsAcrossPagesByStatus`). What the gate does not prove is the numbered list in `docs/adr/keyset-pagination.md` → "Base Query Text Contract", including a Doctrine upgrade re-minting every fingerprint at once (accepted, bounded: cursors are ephemeral).

**(Shared/Search — hardening) La identidad base-query del cursor está acoplada al formato de `getDQL()` de Doctrine.** `DoctrineSearchEngine::baseQueryIdentity()` sella `$queryBuilder->getDQL()` en el fingerprint; su determinismo byte-a-byte entre mint y follow-up es precondición **no guardada** (mitigada sólo con nota en el docblock). Dos ejes de riesgo, sin trigger hoy (los **4** consumidores son fixed-shape con placeholders nombrados — re-medidos uno a uno el 2026-09-20, y son cuatro consumidores del motor, no los 6 que esta bala registró el 2026-09-03 (el árbol tiene cinco `->paginate(`; el quinto es `AuditTimelineKeysetPaginator`, que es el paginador DBAL hermano y acuña su fingerprint de los criterios, no del texto DQL, así que el eje de riesgo de `baseQueryIdentity()` no le aplica): `git log -S` no encuentra ningún consumidor borrado desde entonces, así que el 6 nunca fue. `doctrine/orm` está bloqueado en 3.6.8, el dato que al eje (b) le faltaba: ninguno usa parámetro auto-generado ni JOIN/WHERE condicional por request, y el único `join` del árbol es incondicional): (a) un consumidor futuro con parámetro auto-generado (`?1`, `expr()->in()`) o JOIN/WHERE condicional por request → 422 espurio en la página 2; (b) un upgrade de Doctrine que cambie la generación de DQL re-acuña todos los fingerprints a la vez (acotado — cursores efímeros). Endurecimiento posible: derivar una identidad base-query estable e independiente del formato (p. ej. parts normalizados o un token de identidad explícito), o un guardrail que asegure base-query request-invariante. Ref: `api/src/Shared/Search/Infrastructure/Persistence/Doctrine/DoctrineSearchEngine.php` (`baseQueryIdentity`).

**Ampliado el 2026-10-26 (DW-70): el riesgo ya aplica también al timeline de auditoría.** La frase de arriba según la cual `AuditTimelineKeysetPaginator` «acuña su fingerprint de los criterios, no del texto DQL» dejó de ser cierta: `AuditTimelineKeysetSource::fingerprint()` sella ahora `QueryBuilder::getSQL()` de DBAL. Es el mismo acoplamiento al formato, con el SQL que DBAL renderiza para la plataforma en lugar del DQL: (a) un parámetro posicional o una cláusula condicional por request daría un 422 espurio en la página 2, y (b) un upgrade de `doctrine/dbal` que cambie el renderizado re-acuña todos los fingerprints de auditoría a la vez. Su único consumidor construye hoy una consulta de forma fija y sin `WHERE` propio, así que el disparador sigue sin saltar.

### DW-28: Should User store Email as a Doctrine embeddable (VO as persisted state)?

status: done 2026-09-28
origin: migrated from legacy ledger ("Deferred from: code review of af-1-1-user-aggregate-backoffice-identity-persistencia (2026-07-02)"), 2026-09-24
archived: 2026-10-21

### DW-29: Durability of the audit security branch (write-before-send) against a caller's transaction

status: done 2026-09-28
origin: migrated from legacy ledger ("Deferred from: code review of stories 1.3 & 1.4 (2026-06-24)"), 2026-09-24
archived: 2026-10-21

### DW-30: Residuals of the metadata-to-object coercion: historical audit_log rows stay [] and event_store.metadata still writes []

status: done 2026-09-29
resolution: resolved by sweep bundle dw-event-store-informative-version (#1035)
resolution-undo: e9c25f1139d58488497417fd599a52fe820e5c9fd72ca8394ff120b983635e09 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of the metadata-shape fix (2026-09-22)"), 2026-09-24
archived: 2026-10-21

### DW-31: Nested empty 'changes' still travels as a JSON array and the PWA guard rejects it

status: done 2026-09-24
resolution: resolved by sweep bundle dw-audit-change-metadata-shape
resolution-undo: 83fdd0c39cf8bd1d2b727223562a30b0190f4386896a08a9d24f7158115f442b 2026-09-24 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of the metadata-shape fix (2026-09-22)"), 2026-09-24
archived: 2026-09-28

### DW-32: audit metadata PII-free rule (FR12) has no structural enforcement

status: done 2026-10-23
origin: migrated from legacy ledger ("Deferred from: code review of Epic 1 audit specs (2026-06-23)"), 2026-09-24
archived: 2026-10-24

### DW-33: audit_log.metadata jsonb has no size bound

status: done 2026-10-23
origin: migrated from legacy ledger ("Deferred from: code review of Epic 1 audit specs (2026-06-23)"), 2026-09-24
archived: 2026-10-24

### DW-34: Failure contract of the audit security branch never re-reviewed against its live producer

status: done 2026-09-28
origin: migrated from legacy ledger ("Deferred from: code review of Epic 1 audit specs (2026-06-23)"), 2026-09-24
archived: 2026-10-21

### DW-35: PWA ui → @/context ban has no allowTypeImports carve-out (latent)

origin: migrated from legacy ledger ("Deferred from: code review of spec-pwa-components-boundary-remediation (2026-06-21)"), 2026-09-24
location: pwa/eslint.config.mjs
reason: Hardening only: a future ui primitive needing a @/context/shared type would be blocked; hypothetical with today's cn/ui/erpify-only layer. The other half (cn.ts uncovered) is closed via dependency-cruiser components-root-is-foundational and ui-is-foundational (measured 2026-09-03).
status: done 2026-11-22
resolution: rejected — allowTypeImports in ESLint would only move the failure to the dependency-cruiser gate (tsPreCompilationDeps counts type imports; ui-is-foundational has no exemption). A ui primitive needing a type takes it from @/components.

PWA component-layer gate — latent coverage gap, hardening only (no current break): the `ui → @/context` ban in `pwa/eslint.config.mjs` has no `allowTypeImports` carve-out, so a future `ui` primitive needing a `@/context/shared/**` *type* would be blocked. Still hypothetical with today's `cn`/`ui`/`erpify`-only `@/components` layer. **La otra mitad de esta bala está cerrada (medido 2026-09-03):** decía que `cn.ts` no lo cubría ninguna regla, y hoy sí — `pwa/.dependency-cruiser.cjs` declara `components-root-is-foundational` sobre `^src/components/` (hoy `cn.ts`, que ningún glob `files` de ESLint alcanza) y `ui-is-foundational` prohíbe que `ui/` llegue a `^src/context/`, `^src/app/` o `^src/components/erpify/` **por cualquier número de saltos**, así que el escape `ui → hermano → context` ya no resuelve.

### DW-36: PermissionVoter::supports() is shape-only and relies on two external assumptions

origin: migrated from legacy ledger ("Deferred from: code review of rm-1-nucleo-autorizacion-voter-puerto-politica (2026-07-06)"), 2026-09-24
location: api/src (PermissionVoter), config security access_decision_manager
reason: Correct only while the decision strategy stays affirmative and no dotted non-permission attribute (e.g. feature.flag) is introduced; safe today and mandated by AC5. Future hardening: a namespaced positive marker or resource/action registry plus a test pinning the strategy assumption.
status: done 2026-10-26
resolution: fixed by #1134 — PermissionVoter::supports() asks PublishedPermissions (PermissionCatalog) instead of the attribute's shape, so an unpublished dotted attribute draws no vote and the decision manager denies it (UnpublishedPermissionAttributeDecisionTest, PermissionVoterTest); the affirmative-strategy pin stays in PermissionVoterAccessDecisionTest, and AuthorizationCoreIsClosedForModificationTest keeps proving a new resource edits no part of the core.

**`PermissionVoter::supports()` es sólo-forma (`<resource>.<action>`), así que su corrección de composición depende de dos supuestos externos.** (a) La estrategia del `access_decision_manager` sigue siendo `affirmative` (bajo `unanimous`/`consensus` un DENY del PermissionVoter sobre un atributo no-permiso participaría mal); (b) nunca se introduce un atributo con-punto que NO sea un permiso (p. ej. `feature.flag`) — el voter lo reclamaría y votaría DENY. Hoy es seguro (el vocabulario nativo de Symyfony —`ROLE_*`/`IS_AUTHENTICATED_*`/`PUBLIC_ACCESS`— no lleva punto, y la estrategia es `affirmative` por defecto), y AC5 manda explícitamente el `supports()` basado en forma. Endurecimiento futuro (marcador positivo namespaced o registry de recursos/acciones + test que fije el supuesto de estrategia) = roadmap RM-2+, fuera del alcance aditivo de RM-1.

**Re-medido el 2026-10-24 (#1108): el supuesto (a) queda fijado y el (b) sigue abierto, y es peor de lo que dice esta entrada.**

- **(a) fijado:** `PermissionVoterAccessDecisionTest::testPermissionAttributesAreDecidedAffirmativelyWithThePermissionVoterAsTheirOnlyVoter` lee la estrategia de la decisión que toma el `access_decision_manager` cableado (`AccessDecision::$strategy`) y exige `affirmative`. También exige que `PermissionVoter` sea el único voter que vota sobre un atributo de permiso. Declarar otra estrategia en cualquier fichero de configuración lo pone en rojo.
- **(b) abierto:** el voter no votaría DENY sobre un atributo con punto que no sea un permiso, como dice la entrada. Puede votar **GRANT**. `StaticAuthorizationPolicy` concede por tier cualquier recurso que no esté en `TIER_OPT_OUT`, así que `featureFlag.read` se concede a VIEWER y cualquier `<x>.<y>` a ADMIN (`ADMIN => ['*']`). Bajo `affirmative`, ese GRANT anula el DENY de un voter propio de ese atributo. Que la estrategia sea `affirmative` no lo protege, sino que lo hace posible.
- **Condición de cierre:** un marcador positivo o un registro de recursos y acciones en `PermissionVoter::supports()`. Es un cambio del núcleo de autorización (`AuthorizationCoreIsClosedForModificationTest`) y lo decide el usuario.
- **Hoy:** no existe ningún atributo con punto que no sea un permiso, así que el riesgo no está vivo.

### DW-37: Invitation accept: no negative CSRF test (403 without mutation)

status: done 2026-10-22
origin: migrated from legacy ledger ("Deferred from: code review of ii-4-invitation-accept-pantallas-acceso (2026-07-13)"), 2026-09-24
archived: 2026-10-22

### DW-38: Invitation accept: no assertion that the session id is regenerated (anti-fixation, NFR3)

status: done 2026-10-22
origin: migrated from legacy ledger ("Deferred from: code review of ii-4-invitation-accept-pantallas-acceso (2026-07-13)"), 2026-09-24
archived: 2026-10-22

### DW-39: Public Navbar not auth-aware: authenticated users still see 'Sign in' (and 'Backoffice')

status: done 2026-09-29
resolution: resolved by sweep bundle dw-public-navbar-session-aware (#1035)
resolution-undo: 86daafc5a5042e9f52f2a9dd054271b9d896c4cb2cf567ee0828e525a5e59e9d 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of landing-login-cta (2026-07-15)"), 2026-09-24
archived: 2026-10-21

### DW-40: AC5 permission-completeness sweep has latent blind spots (Expression, access_control, IsGranted subclasses)

origin: migrated from legacy ledger ("Deferred from: code review of u-1-me-deriva-permisos-gateo-can (2026-07-17)"), 2026-09-24
location: api/tests (PermissionCatalogCoversEveryGatedRouteTest)
reason: The sweep only reflects string-literal/constant #[IsGranted]; it cannot see #[IsGranted(new Expression(...))], security.yaml access_control rules, or IsGranted subclasses. All latent (0 in the tree). Harden when the first Expression or access_control gate lands.
status: done 2026-11-22
resolution: sweep now covers IsGranted subclasses, non-literal (Expression) arguments and security.yaml access_control rules on /api, with engine self-tests. Written without running PHPUnit/PHPStan (no vendor in the session container).

**AC5: el barrido de completitud de permisos tiene puntos ciegos latentes.** `PermissionCatalogCoversEveryGatedRouteTest` solo refleja atributos `#[IsGranted]` string-literal/constante. No ve: `#[IsGranted(new Expression(...))]` (Symfony expression-language está instalado), reglas `access_control` de `security.yaml`, ni subclases de `IsGranted` (usa match exacto, e `IsGranted` no es `final`). Todos latentes hoy (0 en el árbol). Reforzar el barrido cuando aterrice el primer gate por Expression o por `access_control`.

**Follow-up 2026-11-28 (review leftover of #1294's handoff, item 5):** the `access_control` half had two blind spots of its own — it skipped any rule whose path lacked a literal `/api`, and it read only the top-level block. That half now lives in its own class, `PermissionCatalogCoversAccessControlTest` (same directory, split out to stay under PHPMD's class size and complexity limits). It reads the `access_control` list of the top level and of every `when@<env>` block, and scopes a rule by what its regex REACHES: matched as `PathRequestMatcher` matches it (`{<path>}`) against every route of `api/.route-manifest.json`, placeholders filled with a UUID. No path reaches everything; a pattern that does not compile, a non-string path and a `request_matcher` fail closed. Still kernel-free; falsification cases cover an unanchored suffix, a character class, an alternation, no path, an empty path, an uncompilable pattern, a request matcher and a `when@prod` block. A rule reaching only a route prod does not serve (`^/api/test/`, the dev hot-reload route) is out of scope by construction. The same assertions passed the CI PHPUnit strict gate on PR #1308 (run 46139211836) before the split.

### DW-41: Behat exact query budget 27 couples the invitation feature to cross-cutting internals

origin: migrated from legacy ledger ("Deferred from: code review of u-2-invitar-alta-invitacion (2026-07-18)"), 2026-09-24
location: api/features/backoffice/identity/invitation_create.feature:47
reason: The exact count folds identity, membership, invitation, event_store, outbox, CDC audit row and BEGIN/COMMIT, so unrelated changes fail an invitation scenario. Accepted house pattern; a repo-wide '<= N' or table-scoped budget would be less false-positive.
status: done 2026-11-22
resolution: invitation_create.feature uses the new ceiling step 'at most 30 requests…' (27 measured). Behat and make php.lint.step-vocabulary not run in the session container.

**(behat · brittleness · low) El presupuesto de query exacto `27` acopla la feature de invitación a internals transversales.** `And 27 requests got executed only for doctrine connection "default"` pliega identity+membership+invitation+event_store+outbox+fila CDC de auditoría+BEGIN/COMMIT; cualquier cambio ajeno al listener de auditoría/outbox/event-store desplaza el número y hace fallar un escenario de *invitación* por una razón no-conductual. Patrón aceptado de la casa (`behat-query-budget-transaction-overhead`); si se quiere endurecer, un `<= N` (o acotado a las tablas de la invitación) repo-wide sería menos falso-positivo. Ref: `api/features/backoffice/identity/invitation_create.feature:47`.

### DW-42: Failed-attempt lockout is a DoS vector against privileged identities — MFA/privileged thresholds still open

origin: migrated from legacy ledger ("Deferred from: code review of u-4-edicion-de-roles-candidato (2026-07-19)"), 2026-09-24
location: api/src/Iam/Identity/Application/LoginAttemptRegistrar.php, api/src/Iam/Identity/Domain/Entity/User.php (lockedUntil)
reason: Per-email lockout lets anyone knowing an admin's email lock them out. Adaptive throttling was rejected with argument (ADR administrative-recovery-channel) and the recovery path landed under #602; mandatory MFA plus privileged thresholds/alerts remains open — review before production. Filtering locked_until in DoctrineActiveAdministratorDirectory is closed and rejected; do not re-propose.
status: done 2026-12-02
resolution: the MFA half shipped as the optional-two-step-verification epic, mfa-1 to mfa-7 (#1308, #1326, #1328, #1329, #1335, #1339, #1345), privileged-lockout alert included; decisions in docs/adr/two-step-verification.md, residuals in PRODUCTION_SECURITY_CHECKLIST.md section 7. The lockout-DoS half stays accepted risk (owner, 2026-11-22).

**(api/Iam/Identity · política de lockout · revisar antes de producción) El lockout por intentos fallidos es un vector de DoS contra identidades privilegiadas.** `LoginAttemptRegistrar::recordFailure` bloquea **por email** (`MAX_FAILED_ATTEMPTS=10`, `PT15M`), así que cualquiera que conozca el email de un admin puede dejarlo sin login; `login_throttling: 5` lo ralentiza a ~2 min desde una IP, pero la dimensión por-IP se sortea rotando origen. **De sus tres direcciones quedan viva una y media** (medido el 2026-09-20, y la mitigación que esta bala declaraba está obsoleta: el canal de recuperación ya no exige acceso al servidor). *Throttling adaptativo por origen/reputación:* **descartado con argumento** en `docs/adr/administrative-recovery-channel.md:79-81` — re-deriva `login_throttling`, abandona el único trabajo documentado del contador persistente, y su clave la controla el atacante y le sale gratis rotarla. *Vía de recuperación documentada:* **aterrizada** bajo #602 — la palanca administrativa de desbloqueo (`UserUnlockController`, `users.unlock`), el canal de secreto de recuperación con su ruta pública `recovery/redeem`, y la guía de operador en `docs/deployment-guide.md`. *MFA obligatoria más umbrales y alertas propias para identidades privilegiadas:* **sigue abierta y #602 no la cubre** — no hay implementación alguna, sólo dos menciones prospectivas en `docs/rules/security.md:51` y `docs/adr/auth-rbac-subsystem.md:23`. Ése es el residuo de esta bala; el resto está cerrado. **Cerrado y descartado:** filtrar `locked_until` en `DoctrineActiveAdministratorDirectory` — acoplaría estado de *autenticación* al invariante de *continuidad administrativa*, convirtiendo un fallo coincidental y autocurativo en una congelación de toda la gestión de identidades disparable por un anónimo (cadena tráfico de red → estado de auth → decisión de autorización). No re-proponer. Ref: `api/src/Iam/Identity/Application/LoginAttemptRegistrar.php`, `api/src/Iam/Identity/Domain/Entity/User.php` (`lockedUntil`).

**Decision 2026-11-22 (owner):** two-step verification is OPTIONAL for everyone, including ADMIN, off by default; the 'mandatory MFA' ask is withdrawn. The MFA half shipped as stories mfa-1 to mfa-7 (privileged-lockout alert included); its decisions are in `docs/adr/two-step-verification.md`. The lockout-DoS half is accepted risk (the lockout fires on wrong passwords before any second factor, so MFA cannot mitigate it).

### DW-43: Realtime feed abandoned after terminal denial is never re-armed, even when permission returns

origin: migrated from legacy ledger ("Deferred from: code review of spec-realtime-authorize-terminal-denial (2026-07-22)"), 2026-09-24
location: pwa/src/context/shared/real-time/infrastructure/useMercureRealtime.ts (handleStreamError)
reason: Deliberate price of cutting the re-authorise loop; the 'realtime unavailable' UI surface was out of scope. Evaluate with that decision: a single long-interval re-arm retry, or an onRealtimeUnavailable seam consumed by the surface.
status: done 2026-11-22
resolution: one bounded re-arm 5 min after a terminal denial (REARM_DELAY_MS), cancelled on unmount/topic change, deferred while the tab is hidden; no loop.
decision: 2026-09-28 Keep open (superseded 2026-11-22: the single bounded re-arm below was built, as the entry itself proposed)

**(pwa/real-time · recuperación · low) Un feed abandonado por denegación terminal no se re-arma nunca, ni cuando el permiso vuelve.** Tras un 401/403 la suscripción se cierra y solo un remontaje (o un cambio de `topicsKey`/`authorizePath`) reintenta: si un ADMIN devuelve el rol un segundo después, la pestaña sigue con datos estáticos hasta una recarga completa, sin señal para el usuario. Es el precio deliberado de cortar el bucle de reautorización; la superficie UI del estado «realtime no disponible» quedó explícitamente fuera de alcance (sería un patrón nuevo — hoy `<Can>` gatea JSX renderizado, no capabilities de fondo). A evaluar junto con esa decisión: un único reintento de re-arme a intervalo largo, o un seam `onRealtimeUnavailable` que la superficie consuma. Ref: `pwa/src/context/shared/real-time/infrastructure/useMercureRealtime.ts` (`handleStreamError`).

### DW-44: Erasure repair path can run without writing a row that names the subject (GDPR_SUBJECT_ERASED)

status: done 2026-09-28
origin: migrated from legacy ledger ("Deferred from: code review of g-2-ids-de-persona-fuera-de-audit-log-metadata (2026-08-04)"), 2026-09-24
archived: 2026-10-21

### DW-45: User preferences (theme, language, notifications) editable and persisted from /backoffice/profile/settings

origin: migrated from legacy ledger ("Deferred from: quick-dev intent split of spec-iam-account-profile (2026-08-04)"), 2026-09-24
location: pwa/src/app/backoffice/profile/settings/page.tsx, pwa/src/context/shared/theme/domain/Theme.ts
reason: Split from the My-account spec as an independent deliverable with its own data model: theme is client-only (localStorage), language does not exist as a concept, and there is no notification channel. Server-side persistence needs a new aggregate/table and endpoint.
status: done 2026-12-24
resolution: #1416 delivers the slice that exists as a concept — the theme, stored server-side in a `UserPreferences` aggregate (`Iam/Preferences`), read and replaced through `GET`/`PUT /api/v1/me/preferences` and editable from `/backoffice/profile/settings`. Not delivered, and recorded in `docs/adr/user-preferences.md` (Consequences) rather than as a new entry: a language preference waits for the i18n module (roadmap 0.6), notification preferences for a notification channel (roadmap 3.2); each is a field on that aggregate when its concept exists.
decision: 2026-09-28 Keep open for a dedicated epic

**(pwa+api · alcance · medium) Preferencias de usuario (tema, idioma, notificaciones) editables y persistidas desde `/backoffice/profile/settings`.** Separado del spec de «Mi cuenta» porque es un entregable independiente con su propio modelo de datos: **no** toca el agregado `User` (que hoy solo lleva `email`, `password_hash`, `roles`, `status`, `failed_attempts`, `locked_until`), sino que exige decidir dónde vive una preferencia — hoy el tema es puramente cliente (`erpify:theme` en localStorage vía `next-themes`), el idioma no existe como concepto (el traductor está apagado, `config/packages/translation.yaml`) y no hay canal de notificaciones que configurar (`notification/domain/` solo materializa `Toast`). Persistirlas server-side implica agregado/tabla nuevos y endpoint propio, revisable y mergeable sin la vista de perfil. Ref: `pwa/src/app/backoffice/profile/settings/page.tsx` (placeholder solo-título), `pwa/src/context/shared/theme/domain/Theme.ts`.

### DW-46: audit_log has no CHECK tying actor_type to actor_id nullability

status: done 2026-09-29
resolution: resolved by sweep bundle dw-audit-log-actor-check-constraints (#1035)
resolution-undo: 616f89c8d7dc406a646d9c76ded067eb47fc34773f56778663cd395af56352ca 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of br-4c-602-observabilidad-del-throttle-de-recuperacion (2026-08-12)"), 2026-09-24
archived: 2026-10-21

### DW-47: audit_log user_agent is client-forgeable as the literal [REDACTED]

status: done 2026-09-28
resolution: resolved by sweep bundle dw-audit-user-agent-sentinel-forgery
resolution-undo: 4f8d06267155660d82fb4f59b2fae8eafa007099e63530253ebb124e4c9c4845 2026-09-28 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of br-4c-602-observabilidad-del-throttle-de-recuperacion (2026-08-12)"), 2026-09-24
archived: 2026-10-21

### DW-48: Audit rows committed between the resource-axis UPDATE and the erasure commit keep request metadata

status: done 2026-09-29
resolution: resolved by sweep bundle dw-serialise-late-audit-writers-on-identity (#1035)
resolution-undo: 9d428fdb4548d84211b380e0baaa40b44b90e5117b8cbfc08e1afa77869fc35f 2026-09-29 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: code review of br-4c-602-observabilidad-del-throttle-de-recuperacion (2026-08-12)"), 2026-09-24
archived: 2026-10-21

### DW-49: Session retention sweep cost asserted rather than measured

origin: migrated from legacy ledger ("Deferred from: code review of br-5-ciclo-de-vida-iam-session (2026-08-14)"), 2026-09-24
location: api/src/Iam/Session (PruneRetiredSessions), iam_session indexes
reason: Neither retention branch is index-served, so each tick is a sequential scan and catch-up adds scans after an outage; unmeasurable today (zero rows, no production), so an index would be speculative — revisit with a real row count.
status: open

**The session retention sweep's cost is asserted rather than measured, unlike the prune it sits beside.** Neither retention branch is served by an index (`iam_session` carries only `iam_session_pkey` and `idx_iam_session_user_id_status`), so each tick is a sequential scan, and the schedule's catch-up means an outage is followed by one deleting sweep plus one full scan per missed period. `audit_log`'s prune has its equivalent cost measured to the millisecond and documented at the statement. Not measurable today — the table holds zero rows in dev and there is no production deployment — so an index would be a speculative optimisation; revisit with a real row count.

**Re-medido el 2026-12-24: sigue abierta, sin dato con el que medir.**

- **Evidencia:** `iam_session` conserva solo `iam_session_pkey` e `idx_iam_session_user_id_status` (`Session.php` y la migración `Version20260710192657`; ninguna migración posterior le añade un índice). El `CLAUDE.md` raíz sigue declarando que ERPify no tiene despliegue en producción, así que no existe un número real de filas.
- **Alcance de la evidencia:** el árbol y sus migraciones. No se consultó ninguna base de datos desplegada.

### DW-50: hardNavigate: a throwing own-caller callback strands the queued losers

status: done 2026-09-28
resolution: resolved by sweep bundle dw-hardnavigate-drain-losers-on-throw
resolution-undo: 905bfed871485deb8609fc4a9cea47bd91ea83216eae17ac60d1043b629464fc 2026-09-28 7374617475733a206f70656e
origin: migrated from legacy ledger ("Deferred from: adversarial pass of the #831 residual fix (2026-08-22)"), 2026-09-24
archived: 2026-10-21

### DW-51: hardNavigate: preemptible is sticky for the claim's life, partly giving back #830's determinism

origin: migrated from legacy ledger ("Deferred from: adversarial pass of the #831 residual fix (2026-08-22)"), 2026-09-24
location: pwa/src/context/shared/navigation/infrastructure/hardNavigate.ts (NavigationClaim.preemptible)
reason: Once hidden while pending, a claim stays preemptible after re-show, so concurrent races resolve last-wins. Deliberate for #831's scenario; revisit if a third hardNavigate caller appears.
status: done 2026-12-24
resolution: closed by #1411 — the review the trigger owed, run over the three call sites and hardened by a second hostile pass. Two layers decide who leaves: the departure claim (first wins, never taken away) and the navigation sink (first wins, unless the holder's tab went hidden while it was pending). The expiry bounce and the credential-replaced reload navigate only while holding the departure, so they never meet at the sink; the sign-out is the only caller that reaches it without the claim. The sign-out's sequence now lives in one function, `beginSignOutDeparture` (`pwa/src/context/shared/navigation/infrastructure/signOutDeparture.ts`), called by the layout and by the tests: it claims on the click and, when somebody else holds the departure, takes it in the same turn that holder lets go, until its own navigation has reported. The sticky `preemptible` flag is kept: with the departure owned by whoever holds the document, the only caller it lets through is a sign-out the user clicked, which is #831's case. The interleavings and what each one ends on are the table below.

**(hardNavigate seam) `preemptible` is sticky for the life of the claim, which partly gives back the determinism #830 bought.** Once the document has been hidden while a navigation is pending, that claim stays preemptible even after the tab is visible again and its budget resumes — so for the rest of its life an ordinary concurrent race resolves last-wins rather than first-wins. Deliberate: #831's own scenario is "the user comes back and clicks Sign out", so clearing the flag on re-show would leave that item open. The cost is real and is recorded rather than implied away; revisit if a third `hardNavigate` caller appears, since two callers is what makes the window unobservable today. Ref: `hardNavigate.ts` (`NavigationClaim.preemptible`).

**Re-medido el 2026-12-24: el trigger ha saltado. La revisión que pedía se hizo en el mismo PR; ver `resolution`.**

- **Evidencia:** `pwa/src` tiene ahora tres llamadas a `hardNavigate` fuera de su propio módulo y de los tests: `BackOfficeLayoutClient.tsx` (cierre de sesión), y dos en `FetchHttpClient.ts` — el rebote por sesión caducada y, desde #1339 (2026-12-02), la recarga tras sustituir la credencial (`DepartureReason.CREDENTIAL_REPLACED`). Los módulos que la importan siguen siendo dos.
- **Qué significa:** la entrada pedía revisar la decisión «si aparece un tercer llamante», porque dos llamantes eran lo que hacía inobservable la ventana last-wins de un claim `preemptible`. La tercera llamada vive en el mismo módulo que la segunda y pasa por `claimDeparture()`, así que puede que no abra una carrera nueva; eso no está medido.

**Tabla de carreras (2026-12-24).** B = rebote por sesión caducada (a `/login?reason=session-expired`), R = recarga por credencial sustituida (a la página actual), S = cierre de sesión (a `/`).

| # | Pendiente | Después | ¿El titular estuvo oculto? | Qué ocurre | Destino | Veredicto |
|---|---|---|---|---|---|---|
| 1 | B | R | da igual | R no puede reclamar la salida | login | correcto, fijado |
| 2 | R | B | da igual | B no puede reclamar | página recargada | correcto, fijado |
| 3 | S con la salida | B o R | da igual | ninguno puede reclamar | landing | correcto, fijado |
| 4 | B | S | no | S espera detrás de B | login | correcto, ya fijado |
| 5 | B | S | sí | S toma el documento; B suelta la salida y S la toma en el mismo turno | landing | corregido: antes la salida quedaba libre y el siguiente 401 podía reclamarla |
| 6 | R | S | no | S espera detrás de R | página recargada y, con la sesión revocada, la pantalla de login | aceptado; el paso «luego login» ocurre en un documento nuevo y un test unitario no lo alcanza |
| 7 | R | S | sí | como la 5 | landing | corregido, fijado a través del transporte y del layout |
| 8 | R retenida por una superficie | más 401 | — | dentro de la ventana de 30 s se tragan; pasada la ventana rebotan | recarga al soltar, o login | corregido y acotado; el residual está en `PRODUCTION_SECURITY_CHECKLIST.md` §7 |
| 9 | R, no se fue | 401 | — | R suelta; el marcador está gastado | login | correcto, fijado |
| 10 | B | S, y el presupuesto de B se agota durante la revocación | no | B suelta y S toma la salida en ese turno; los 401 de la revocación no pueden iniciar otro rebote | landing | corregido: un reintento al terminar la revocación dejaba una ventana de hasta 3 s (`SIGN_OUT_BUDGET_MS`), así que S escucha la liberación con `subscribeToDeparture`, que ya existía |
| 11 | B (el segundo, uno por debajo del tope) | S | sí | S toma el documento; B recibe `preempted` y no lo cuenta como rebote fallido | landing | corregido: contado, alcanzaba el tope y dejaba `SESSION_EXPIRED` reclamada para siempre sobre un cierre de sesión |

Fijado en `pwa/tests/context/shared/http-client/infrastructure/FetchHttpClient.test.ts` («three departures over one navigation sink» y los dos casos de recarga retenida), `pwa/tests/app/backoffice/backOfficeLayoutClient.test.tsx` (las dos variantes con pestaña oculta) y `pwa/tests/context/shared/navigation/infrastructure/hardNavigate.test.ts` (el informe `preempted`).

### DW-52: Un metadata.changes almacenado como null o escalar se sirve tal cual y el guard PWA rechaza todo el sobre del detalle.

status: done 2026-09-28
resolution: resolved by sweep bundle dw-audit-detail-changes-shape
resolution-undo: 47b99c0a536e6197cb31dd804d9cd38d0ebecf361b4b3d51d5618b3a4186e8db 2026-09-28 7374617475733a206f70656e
origin: spec-deferred 0d11259c1d42
source_spec: `spec-audit-change-metadata-shape.md`
severity: low
archived: 2026-10-21

### DW-53: CLAUDE.md "Required checks" no nombra que añadir una mutación sobre event_store/audit_log exige una línea en SANCTIONED de SanctionedLogMutationGateTest más la decisión en el ADR.

status: done 2026-09-28
origin: spec-deferred 95691e997eda
source_spec: `spec-dw-9-sanctioned-mutation-gate.md`
severity: low
archived: 2026-09-28

### DW-54: El merge de pila sólo modela `command`; `include:`, `extends:`, `profiles:`, `entrypoint:` y `deploy.replicas: 0` en un overlay se ignoran en silencio.

status: done 2026-09-25
origin: spec-deferred e0a580f06eae
source_spec: `spec-dw-10-schedule-gate-dev-overlay.md`
severity: medium
archived: 2026-09-28

### DW-55: El bullet "Declaring an #[AsSchedule]" del CLAUDE.md raíz no menciona que un `command:` en un overlay reemplaza el de la base.

status: done 2026-09-28
origin: spec-deferred ea851dd8e2c3
source_spec: `spec-dw-10-schedule-gate-dev-overlay.md`
severity: low
archived: 2026-09-28

### DW-56: El bullet «Reading the clock in a test» del CLAUDE.md raíz no menciona el guardarraíl de FixedClock ni la retirada de los setters de Timestamped.

status: done 2026-09-28
origin: spec-deferred e33d5b51c137
source_spec: `spec-dw-25-suite-clock-seed-alignment.md`
severity: low
archived: 2026-09-28

### DW-57: Cinco tests preexistentes siguen llamando a SystemClock::reset(), que docs/rules/testing.md prohíbe.

status: done 2026-09-25
origin: spec-deferred b9870c785d25
source_spec: `spec-dw-25-suite-clock-seed-alignment.md`
severity: low
archived: 2026-09-28

### DW-58: Los tests que construyen sesiones ya caducadas con SessionMother::active(expiresAt: <pasado>) siguen produciendo filas con caducidad anterior a su createdAt, y el guardarraíl no lo ve.

status: done 2026-09-25
origin: spec-deferred c8d88fb2b946
source_spec: `spec-dw-25-suite-clock-seed-alignment.md`
severity: medium
archived: 2026-09-28

### DW-59: Registrar en docs/rules/security.md el patrón «un límite por path se evalúa como el router: PathRequestMatcher sobre el path decodificado, nunca str_starts_with(getPathInfo())».

status: done 2026-09-28
origin: spec-deferred ea65b7a10c18
source_spec: `spec-dw-26-api-boundary-single-definition.md`
severity: low
archived: 2026-10-21

### DW-60: Las filas de audit_log persistidas antes de este cambio con un User-Agent igual a [REDACTED] no se reescriben.

status: done 2026-10-23
origin: spec-deferred ee2d683b793e
source_spec: `spec-dw-47-audit-user-agent-sentinel-forgery.md`
severity: low
archived: 2026-10-24

### DW-61: docs/rules/security.md y docs/rules/database.md describen el centinela [REDACTED] y sus dos escritores sin mencionar su reserva ni la reescritura [client-supplied].

status: done 2026-09-28
origin: spec-deferred 0a417c155324
source_spec: `spec-dw-47-audit-user-agent-sentinel-forgery.md`
severity: low
archived: 2026-10-21

### DW-62: Una fila de nivel change SIN clave changes sigue pintando «No changes recorded», afirmación igual de desconocida que la del diff ilegible.

status: done 2026-09-28
origin: spec-deferred 3f20d89e3077
source_spec: `spec-dw-52-audit-detail-changes-shape.md`
severity: low
archived: 2026-10-21

### DW-63: Un changes escalar corrupto nunca pasó por el sellado por campo, así que podría llevar PII sin cifrar servida tal cual por la ruta de detalle.

status: done 2026-10-03
origin: spec-deferred fb38058ee328
source_spec: `spec-dw-52-audit-detail-changes-shape.md`
severity: low
archived: 2026-10-22

### DW-64: event_store.payload se escribe como array JSON `[]` para eventos cuyo toPrimitives() está vacío (p.ej. BankDeletedDomainEvent).

status: done 2026-09-29
origin: spec-deferred 8e448123a8db
source_spec: `spec-dw-16-30-event-store-informative-version.md`
severity: low
archived: 2026-10-21

### DW-65: RepositoryUniqueViolationTest no tiene caso para el puerto `image` de ConcurrentUniqueWrite.

status: done 2026-09-29
origin: spec-deferred 1ab3b10287b9
source_spec: `spec-dw-16-30-event-store-informative-version.md`
severity: low
archived: 2026-10-21

### DW-66: La sonda en frío de /me que se resuelve después de un login() puede pisar la sesión recién obtenida.

status: done 2026-09-29
origin: spec-deferred 3ae2cbd0cfb3
source_spec: `spec-dw-22-pwa-me-503-to-maintenance.md`
severity: low
archived: 2026-10-21

### DW-67: Un re-sondeo de /me disparado por navegación puede pisar el resultado de un login() o logout() posterior.

status: done 2026-09-29
origin: spec-deferred 64a9c85297cc
source_spec: `spec-dw-22-pwa-me-503-to-maintenance.md`
severity: low
archived: 2026-10-21

### DW-68: audit_log.level no tiene CHECK; una fila escrita por SQL crudo con un level desconocido o mal capitalizado no la casa ninguna pasada del pruner.

status: done 2026-09-29
origin: spec-deferred 473433d709dd
source_spec: `spec-dw-46-audit-log-actor-check-constraints.md`
severity: low
archived: 2026-10-21

### DW-69: Otros dos escritores post-commit nombran al sujeto en resource_id sin bloquear identity_user: RecordLockoutNoticeAuditBestEffort y RecordRecoverySecretAuditBestEffort.

status: done 2026-09-29
origin: spec-deferred d63734244a81
source_spec: `spec-dw-48-serialise-late-audit-writers-on-identity.md`
severity: medium
archived: 2026-10-21


### DW-70: La huella del cursor del timeline de auditoría no incluye su consulta base (la divergencia de #457 sigue en el lado DBAL)

origin: cierre de #373 tras #1108, decisión del usuario, 2026-10-25
location: api/src/Backoffice/Audit/Infrastructure/Persistence/Dbal/AuditTimelineKeysetSource.php (fingerprint()), api/src/Shared/Search/Infrastructure/Persistence/Doctrine/DoctrineSearchEngine.php (baseQueryIdentity())
reason: #457 ató la huella ORM a la consulta base; la DBAL de auditoría hashea un `'table' => 'audit_log'` fijo. Hoy no es explotable porque esa consulta base es una sola y sin ámbito. Unificar los dos esquemas invalida una vez todos los cursores de auditoría en vuelo, así que se mantuvo idéntica en #1108.
status: done 2026-10-26
resolution: fixed by #1134 — `AuditTimelineKeysetSource::fingerprint()` adds the base query's rendered SQL (shape, not bound values); `AuditTimelineBaseQueryScopeTest` replays a cursor across two base queries and expects `InvalidCursor` (cause fingerprint). Audit cursors in flight at that deploy get one 422 `invalid-cursor`; reloading the screen restarts from page 1.
severity: low

**Qué entra hoy en la huella de auditoría:** `table`, `sort`, `direction`, `limit` y `filters` (`AuditTimelineKeysetSource::fingerprint()`). La consulta base no entra. El lado ORM sí la ata desde #457 (`QueryExecutionTrace` lleva `baseQueryIdentity()`). #1108 unificó el algoritmo, no los dos esquemas de huella. Los mantuvo byte a byte para que los cursores emitidos antes del despliegue sigan resolviéndose.

**Por qué no es un riesgo vivo:** `DbalAuditTimelineRepository::search()` construye una única consulta base, `SELECT … FROM audit_log a`, sin ningún `WHERE` fuera de los filtros, y los filtros sí entran en la huella. No existe otro listado de `audit_log` sobre el que se pueda reproducir un cursor ajeno.

**Disparador, revisar cuando:**
- se añada un segundo listado de auditoría con ámbito propio fuera de los filtros (por ejemplo, el timeline de un recurso o de un actor fijado por la ruta), o
- la consulta base del timeline gane cualquier `WHERE`, `JOIN` o `GROUP BY`.

En ese momento, un cursor de un ámbito se podría reproducir sobre otro: es la clase de defecto que cerró #457.

**Forma del cierre:**
- Derivar la identidad de la consulta base del `QueryBuilder` DBAL, igual que hace `baseQueryIdentity()` con el DQL, e incluirla en `fingerprint()`.
- Aceptar el 422 único sobre los cursores en vuelo del despliegue que lo introduzca, y anotarlo en el PR.
- Añadir un test que reproduzca un cursor de un ámbito sobre otro y espere `InvalidCursor`.

### DW-71: npm audit reportó 7 vulnerabilidades altas que no se reproducen en pwa/

origin: sesión de mantenimiento, petición del usuario, 2026-10-26
location: pwa/package-lock.json, pwa/node_modules
reason: el usuario vio 7 altas en `npm audit`; sobre `main` en 3e1a856 el lockfile de pwa/ da 0, y no se sabe dónde se ejecutó el audit que dio 7.
status: done 2026-11-28
resolution: (#1308) no se reproduce. `npm ci` y después `npm audit --json` en `pwa/` sobre 0d3cbeb (2026-11-28): 0 vulnerabilidades de cualquier severidad en 789 dependencias, también con `--omit=dev`. Causa: ningún lockfile desde #1112 da altas (medido el 2026-10-26 y otra vez hoy, con el lock movido por última vez en f37a84c); el 7 salió de un árbol que no era este lock (hipótesis 1 o 2). Sin cambios en el lock. Las alertas de Dependabot del repositorio no se revisaron: la sesión no tiene herramienta para leerlas.
severity: medium

**Medido el 2026-10-26:**
- `npm audit` en `pwa/` sobre 3e1a856: 0 vulnerabilidades en 858 dependencias. El endpoint de avisos responde: `lodash@4.17.20` devuelve su alta.
- Las 687 versiones instaladas en `pwa/node_modules`, consultadas contra `/-/npm/v1/security/advisories/bulk`: 0 avisos.
- Historia del lockfile: `8b7bbd4` (#1111) tenía 3 altas, `fe40884` (#1104) 4 altas y 1 moderada, `ce45691` 3 críticas, 9 altas y 8 moderadas; desde `1c8aca9` (#1112), 0. Ninguna revisión da 7.

**Hipótesis, por orden:**
1. El audit se lanzó en un entorno desechable de `eslint-plugin-sonarjs` con su propio lockfile. Se borró en esta sesión y no se puede comprobar. Rehecho con las versiones de hoy da 0.
2. La copia local de `pwa/package-lock.json` es anterior a #1112. Comprobar `git log -1 -- pwa/package-lock.json`.
3. Son alertas de Dependabot en GitHub y no la salida de `npm audit`.

**Para cerrarla:**
- Volver a ejecutar `npm audit --json` en la máquina nueva, desde `pwa/` y después de `git pull`, y anotar la carpeta.
- Si da 0, cerrar con `status: done` y la causa.
- Si da altas, arreglarlas en un PR (`npm audit fix` sin `--force`, o un `overrides` justificado) y leer las versiones resueltas del lock antes de commitear.
- Revisar también las alertas de Dependabot del repositorio.

**Aparte:** el `pwa/node_modules` de esa sesión no coincidía con el lock. Sobraban `@google/genai` y `@protobufjs/*`, y `@hookform/resolvers` estaba en 5.9.1 frente a `^5.9.2`. Reinstalar con `npm ci` en el contenedor `pwa` antes de auditar.

### DW-72: Controles del back-office por debajo de 44 px en táctil tras #1141

origin: revisión de tres capas de #1141, 2026-10-27
location: pwa/src/components/ui, pwa/src/components/erpify, pwa/src/app/backoffice, pwa/src/context/backoffice/audit
reason: #1141 lleva a 44 px (`any-pointer-coarse:`) la paginación keyset y los controles principales de las barras de filtros. El resto no se toca, porque arreglarlo en las variantes de `Button` o de `Input` afecta a todos los formularios y pide decisión de diseño.
status: done 2026-11-22
resolution: any-pointer-coarse 44px in button-variants/input and the h-9 selects; chip-remove buttons 24px (44px on coarse). A Playwright case with a touch profile measures 44px on the buttons of the back-office top bar only; the filter bars, rows, chips and forms are held by class-string tests.
severity: medium

**Inventario medido el 2026-10-27 (alto en táctil, sin cambios respecto a escritorio):**
- **16 px, por debajo incluso del mínimo de 24 px de WCAG 2.2 (2.5.8):** el botón de quitar de los chips de filtro activo (`size-4`) en `BanksActiveFilters.tsx` y `BankAccountsActiveFilters.tsx`. Primero hay que comprobar si se acoge a la excepción de espaciado de 2.5.8. Si no se acoge, es lo primero que hay que arreglar.
- **28 px (`Button` `size="sm"` / `icon-sm`):** las acciones de fila (`UserRowActions`, `BankRowActions`), `ListDisplayToggles` (`DensityToggle`, `ResourceColumnPicker`), `ResourceViewToggle`, "Clear all" en los paneles de filtros, y en `AuditFilterBar` `audit-filter-bar__correlation-clear` y `audit-filter-bar__reset`.
- **32 px:** el `Input` compartido (`h-8`) fuera de los buscadores de lista.
- **36 px:** los `<select>` de los paneles de filtros y de los controles de estado (`h-9`), en `UsersFilters`, `BanksFilters`, `BankAccountsFilters`, `AuditFilterBar`, `UserStatusControl`, `UserEraseControl`, `BankAccountStatusControl` y `BankAccountForm`.

**Para cerrarla:**
- Decidir si el tamaño táctil va en las variantes (`button-variants.ts`, `input.tsx`) o control a control. En las variantes llega a todo con un solo cambio, pero cambia la densidad de cada formulario en dispositivos con pantalla táctil.
- Medir en Playwright con un perfil de dispositivo táctil, no solo por clase: jsdom no evalúa media queries.

**Follow-up 2026-11-28 (review leftover of #1294's handoff, item 5):** the h-9 half of `pwa/tests/components/ui/touchTargets.test.tsx` no longer lists nine files by hand. It reads every class string under `src/` from the TypeScript AST, treats one as a control when it carries an interaction-state variant or is the `className` of an intrinsic interactive element, and asserts its own universe (file floor, sentinel, a floor of 9 control strings against the 11 found); a bare `h-9` planted in `UsersFilters.tsx` reds it.

**Follow-up 2027-01-01 (touch profile):** `pwa/tests/e2e/shared/organization-switcher.spec.ts`, "on a touch screen", opens the banks list in Chromium with `hasTouch` at 375, 768 and 820 px, the sidebar open and a long organization name. It proves no sideways scroll, 44 px on every button of the top bar at 768 and 820 px, and a way to the notifications at the three widths. It measures nothing else of the inventory above.

### DW-73: El bloqueo de cuenta confirma la contraseña correcta mientras está en vigor

origin: auditoría de seguridad de #1091, 2026-10-23
location: api/src/Iam/Identity/Infrastructure/Security/UserChecker.php (checkPostAuth), api/src/Iam/Identity/Domain/Entity/User.php (recordFailedAttempt), docs/adr/identity-invitation-lifecycle.md (D12)
reason: el bloqueo se lee después de verificar la contraseña, así que una cuenta bloqueada responde 401 a la incorrecta y 403 `account-locked` a la correcta, y no cuenta fallos mientras dura. Retrasa 15 minutos el uso de una contraseña adivinada sin limitar los intentos. El arreglo choca con D12 y la decisión es del product owner.
status: done 2026-11-02
severity: high
resolution: opción B, extendida a `SUSPENDED` y `DEACTIVATED` (decisión del product owner, 2026-11-02, consultada con el arquitecto). Las tres se rechazan antes de verificar la contraseña con el 401 uniforme detrás de `PreIdentityTimingFloor`: los estados en `UserChecker::checkPreAuth`, el bloqueo en `LockedIdentityLoginRefusalListener` (no en `checkPreAuth`, porque `Security::login()` también lo ejecuta y el canje del secreto de recuperación inicia sesión antes de levantar el bloqueo). D4, D7, D10 y D12 de `identity-invitation-lifecycle.md` reescritos; `account-locked` y `AccountLocked` retirados; la PWA pierde el muro "bloqueada" y el mensaje genérico nombra las tres salidas. PR #1167 (rama `fix/iam-login-status-pre-auth-m68h`). La clave de `login_throttling` queda como entrada propia en §7 (*The login throttle keys on the address as typed*), sin medir.

**Registrado en `PRODUCTION_SECURITY_CHECKLIST.md` §7** (*The persisted lockout confirmed a correct password, and so did the suspended and deactivated walls*, cerrada).

**Orden: es la primera de DW-73…DW-78.** Es la más grave; las demás no dependen de ella y pueden ir después en cualquier orden.

**Decisión pendiente del product owner (D12, anotada el 2026-11-02):** qué responde el login a una cuenta bloqueada.
- **A — mantener D12 tal cual:** se verifica la contraseña y, si es correcta, 403 `account-locked`. Es lo que hay hoy y es el defecto: durante el bloqueo se puede seguir adivinando sin límite propio, y la respuesta delata el acierto.
- **B — recomendada: comprobar el bloqueo antes de verificar y responder el 401 uniforme**, pagando `PreIdentityTimingFloor`. Durante el bloqueo no se verifica ninguna contraseña, así que no hay oráculo. Tampoco abre enumeración, porque una cuenta inexistente también recibe 401 con el mismo coste. Precio: el usuario legítimo deja de ver "cuenta bloqueada" en la puerta. Se cubre con el correo de `NotifyLockedIdentities`, que ya se envía, y con un texto genérico en el formulario ("si no puedes entrar, revisa tu correo o restablece la contraseña"). El reset ya limpia el bloqueo (D9).
- **Descartada — 403 `account-locked` sin verificar la contraseña:** es un oráculo de enumeración anónimo. Diez fallos bloquean solo una cuenta que existe, así que el 403 posterior confirma que existe.
- **Descartada — seguir verificando pero contar los fallos durante el bloqueo:** alarga el bloqueo, pero el 403 sigue delatando la contraseña correcta.
- **Pregunta aparte, mismo patrón:** `SUSPENDED` también responde 403 `account-suspended` solo con la contraseña correcta, y `recordFailedAttempt` no cuenta fallos en cuentas no `ACTIVE`. No hay transición de vuelta a `ACTIVE`, así que la contraseña no sirve para entrar aquí, pero sí confirma una contraseña que la persona puede reutilizar en otros sitios. Decidir si se trata igual o si se mantiene el mensaje porque indica a quién acudir.

**Para cerrarla:**
- **Decisión previa:** revisar D12 con las opciones de arriba. Su premisa es que, una vez probada la identidad, el 403 específico ayuda. Quien sondea una cuenta bloqueada no ha probado nada, la está adivinando.
- **Arreglo propuesto:** comprobar `isLockedAt()` en `checkPreAuth`, antes de verificar, y responder el 401 uniforme detrás de `PreIdentityTimingFloor`. El dueño ya se entera por el correo de `NotifyLockedIdentities`. Coste: el usuario legítimo pierde el mensaje "cuenta bloqueada" en la puerta.
- **Tests:** un escenario Behat en `login.feature` donde una cuenta bloqueada con la contraseña correcta reciba 401 `unauthorized`, no 403. Revisar los escenarios que hoy esperan `account-locked` tras credenciales correctas.
- **Relacionado, sin medir:** la clave de `login_throttling` es el usuario tal como se escribió, en minúsculas, mientras que `Email` también quita espacios de los extremos y caracteres de anchura cero y normaliza a NFC. Varias grafías de la misma identidad pueden tener cada una su propio contador. Medirlo y, si se confirma, canonicalizar la clave igual que `Email`.

### DW-74: La latencia de `/forgot-password` distingue una cuenta activa de cualquier otra dirección

origin: auditoría de seguridad de #1091, 2026-10-23
location: api/src/Iam/Identity/Application/RequestPasswordReset.php
reason: el suelo de tiempo se suma a todas las ramas en vez de rellenarlas hasta un plazo fijo. La rama `ACTIVE` paga además una transacción con `FOR UPDATE` y un envío SMTP síncrono antes del 202. Contradice D10 ("identical observable work").
status: done 2026-11-22
resolution: password-reset request work (FOR UPDATE supersede, token insert, event publish, SMTP send) moved to kernel.terminate (PasswordResetRequestListener); every branch pays the same work before the 202. Closure holds by construction; NO paired timing run against a real relay was done. Plaintext token never touches Messenger. Residual: a request killed before terminate loses the reset.
severity: medium

**Registrado en `PRODUCTION_SECURITY_CHECKLIST.md` §7** (*`/forgot-password` latency … — closed*).

**Verification still owed (review 2026-11-22):** a paired timing run against a real relay and a check that the response is flushed before `kernel.terminate` under FrankenPHP. Neither exists; the closure is by construction. Review follow-ups: the caller gate now exists (`PasswordResetRequestCallerGateTest`); explicit priorities between the two terminate listeners are NOT needed (a request sets exactly one of the two attributes, so both never run for one request, and `RequestTransactionBoundaryListener` rolls back leaked transactions at -2048). Still owed: a recording-logger test of the failure report.

**Para cerrarla:**
- **Medir primero:** la diferencia contra un relay SMTP real, con muestras pareadas de una dirección activa y otra desconocida, como la medición que llevó la proyección del throttle a `kernel.terminate`.
- **Arreglo preferido:** responder primero y emitir el token y enviar el correo en `kernel.terminate`, igual que ya hace la proyección de auditoría del throttle de recuperación. Ojo con que el token en claro no puede pasar por ningún transporte persistido: por eso `SendEmailMessage` no está enrutado.
- **Alternativa:** rellenar todas las ramas hasta un plazo fijo. Es más simple, pero el plazo tiene que cubrir el peor caso del SMTP (`MAILER_SMTP_TIMEOUT` por cada ida y vuelta).
- **Al cerrar:** corregir D10 y el texto de §6 que remite a esta entrada.

**2026-11-22:** not attempted: needs paired SMTP timing data and rework of synchronous tests that cannot run without vendor/docker.

### DW-75: La CSP de producción admite scripts inline

origin: auditoría de seguridad de #1091, 2026-10-23
location: pwa/next.config.ts (headers), pwa/src/proxy.ts, pwa/CLAUDE.md
reason: `script-src 'self' 'unsafe-inline'` sin nonce y `img-src https:`. Hoy no hay ningún sumidero de XSS en `pwa/src`, pero la CSP no aporta nada como segunda línea y deja `img-src` como canal de exfiltración.
status: done 2026-11-22
resolution: per-request nonce CSP in src/proxy.ts (script-src 'self' 'nonce-…' 'strict-dynamic'), img-src narrowed, next.config no longer emits a CSP. Verified in Chromium against next build + next start (no violations, hydration and theme toggle work). Cost: all 74 routes now render per request (was 67 static of 75). Not verified: Docker/Caddy path, dev HMR, a real Sentry event, real API. style-src keeps 'unsafe-inline'.
severity: medium

**Registrado en `PRODUCTION_SECURITY_CHECKLIST.md` §7** (*Production CSP admits inline script*).

**Para cerrarla:**
- Generar un nonce por petición en `pwa/src/proxy.ts`, pasarlo por cabecera a Next y emitir `script-src 'self' 'nonce-…' 'strict-dynamic'`. Hace falta ampliar el matcher del proxy a las páginas y que estas se rendericen de forma dinámica, lo que cambia el cacheo estático.
- Estrechar `img-src` a los orígenes que la app usa de verdad.
- Ampliar `pwa/tests/next-config-headers.test.ts` para que falle si vuelve `'unsafe-inline'` en `script-src` de producción.
- Medir el impacto en rendimiento antes de mergear, porque perder el render estático tiene coste.

**2026-11-22:** img-src narrowed (no https:) and pinned by tests; script-src nonce NOT implemented — needs a running build to verify (steps in PRODUCTION_SECURITY_CHECKLIST §7). An `it.fails` test pins 'unsafe-inline'; flip it when the nonce lands.

### DW-76: La cookie de suscripción de Mercure sobrevive al cierre de sesión y a la suspensión

origin: auditoría de seguridad de #1091, 2026-10-23
location: api/src/Backoffice/Bank/Infrastructure/Controller/BankRealtimeAuthorizeController.php, api/src/Backoffice/BankAccount/Infrastructure/Controller/BankAccountRealtimeAuthorizeController.php, api/src/Iam/Session (revocación)
reason: los dos controladores fijan `mercureAuthorization`, un JWT cuya vida no está fijada en la configuración, y nada en `api/src` la borra. Cerrar sesión, revocar sesiones, suspender o desactivar la dejan válida, y el hub no comprueba revocaciones. Solo expone ids de bancos y cuentas, sin IBAN ni titular.
status: done 2026-11-22
resolution: sign-out clears mercureAuthorization; mercure default_cookie_lifetime 900. Residual: cookies in other browsers survive revocation/suspension up to 15 min; the two authorize endpoints overwrite each other's cookie. PHPUnit/PHPStan not run.
severity: low

**Registrado en `PRODUCTION_SECURITY_CHECKLIST.md` §7** (*The Mercure subscriber cookie outlives the session that obtained it*).

**Para cerrarla:**
- Llamar a `Authorization::createClearCookie()` en la respuesta de cierre de sesión (`revoke-current`).
- **Medir primero:** el `exp` del JWT que emite `createCookie`. `mercure.default_cookie_lifetime` no está fijado y por defecto toma `framework.session.cookie_lifetime`; §7 dice "una hora", y eso no está verificado.
- Fijar `default_cookie_lifetime` en minutos y que el PWA vuelva a autorizar al reconectar.
- **Aparte, funcional:** las dos rutas escriben la misma cookie, así que autorizar un canal sobrescribe los permisos del otro. Comprobarlo al tocarlas.

**Review 2026-11-22 (bmad-code-review, 4 layers):** the 900 s value bounds NEW connections only (an open stream keeps delivering until it closes), is pinned by no test, and the `catch (Throwable)` branch of the sign-out clear has no test. Deferred, not patched: a functional test over the container-built `Authorization` needs a running stack (not available in the session). Revoke-others, suspension and deactivation still do not clear anything.

**Follow-up 2026-11-28 (review leftover of #1294's handoff, item 5):** the `catch (Throwable)` branch of the sign-out clear now has a unit test, `RevokeCurrentSessionControllerMercureClearFailureTest` (its own class, to stay under PHPMD's coupling limit): with no current session, a request on a different second-level domain from the hub's public URL makes the real `Authorization::createClearCookie()` throw, and the controller still invalidates the native session, answers 204, sets no cookie and logs exactly one warning carrying the Mercure `RuntimeException`. The 900 s pin and the other residuals above are unchanged.

### DW-77: Comprobar si el túnel de Sentry reenvía a proyectos de terceros

origin: auditoría de seguridad de #1091, 2026-10-23
location: pwa/next.config.ts (`tunnelRoute: "/monitoring"`), pwa/src/proxy.ts
reason: sin verificar. El túnel de `@sentry/nextjs` toma la organización y el proyecto de los parámetros `o`/`p` de la petición. Si no los contrasta con el DSN configurado, cualquiera puede usar el origen de ERPify como relay gratuito hacia sus propios proyectos de Sentry. Hoy solo lo acota el límite de 60 peticiones por minuto e IP.
status: done 2026-11-28
resolution: (#1308) no reenvía. En la versión instalada (`@sentry/nextjs` 11.13.0, `@sentry/core` 11.13.0) el túnel ya no usa `o`/`p`: el destino sale de la cabecera del envelope y solo se acepta el DSN del propio cliente de servidor, que es el mismo `NEXT_PUBLIC_SENTRY_DSN` (`sentryInitOptions.ts`). Sin cambios en `proxy.ts`. Evidencia abajo; la prueba contra el stack no se hizo (sin Docker en la sesión).
severity: low

**Para cerrarla:**
- **Verificar primero:** leer en `pwa/node_modules/@sentry/nextjs` cómo resuelve el destino el rewrite del túnel en la versión instalada, y probar contra el stack un POST a `/monitoring?o=<otra-org>&p=<otro-proyecto>`.
- **Si reenvía:** rechazar en `proxy.ts` cualquier `/monitoring` cuyos `o`/`p` no coincidan con `NEXT_PUBLIC_SENTRY_DSN`, con un test en `pwa/tests/`.
- **Si no reenvía:** cerrar con `status: done` y la evidencia.

**Evidencia, leída el 2026-11-28 en `pwa/node_modules` instalado con `npm ci` sobre 0d3cbeb:**
- `@sentry/nextjs/build/cjs/server/index.js:95-101`: con `tunnelRoute` el SDK de servidor registra un túnel gestionado (`_INTERNAL_setTunnelDefaults` con `tunnel: { path: "/monitoring" }`) e instala los hooks de Node que lo atienden antes que la app. El rewrite de `config/withSentryConfig/tunnel.js:53-82` solo se aplica en builds de Vercel y apunta a `/sentry-tunnel`, no a la ingesta.
- `@sentry/core/build/cjs/chunks/trace-info.js:1745-1756` (`setServedTunnel`) y `:1906-1910` (`resolveAllowedDsns`): la lista permitida es `tunnelOptions.allowedDsns` más el DSN del cliente; ERPify no pasa `allowedDsns`, así que es solo su propio DSN.
- `trace-info.js:2062`: sin DSN permitido responde 500 `Tunnel not configured`. `:2088-2105` (`resolveIngestUrl`): lee `dsn` de la primera línea del envelope y, si no es exactamente uno permitido, responde 403 `DSN not allowed` sin hacer el `fetch`; la URL de ingesta se construye a partir de ese DSN, no de la petición.
- Ningún fichero de `@sentry/nextjs` ni de `@sentry/core` lee `o` o `p` de la query.

**Reabrir si** `@sentry/nextjs` baja de 11, si `sentryInitOptions` pasa `allowedDsns` o un DSN de servidor distinto del del navegador, o si una subida cambia `resolveIngestUrl`.

### DW-78: El arranque del contenedor `php` en CI falla de forma intermitente al descargar dependencias

origin: CI de #1091, 2026-10-23
location: api/frankenphp/docker-entrypoint.sh (composer install), .github/workflows/ci.yml, make/docker.mk (docker.up.wait.no-build)
reason: dos jobs distintos (API Behat en 2d635b1 y PWA E2E shard 1 en 9de680f) murieron sin ejecutar ningún test porque `composer install` del entrypoint no terminó de descargar paquetes (`library::Connection refused`) y el contenedor nunca quedó sano. La sesión no podía relanzar jobs (403) y hubo que pedírselo al usuario.
status: done 2026-12-22
resolution: fixed in #1390 (`compose.ci.yaml`); causa establecida en #1429. El cierre anterior (#1308, 2026-11-28, «no se repite») era erróneo: volvió a fallar en los runs 49179378225 (Behat, 2026-12-13), 50595527772 (PHPUnit, 2026-12-20) y 51007436263 (dos jobs, 2026-12-22). Los cuatro logs dicen lo mismo en el primer arranque de `php`: `failed to bind host port 0.0.0.0:443/tcp: address already in use`. El error de red de composer es la consecuencia: el reintento de `make/docker.mk` arranca el mismo contenedor, que ya no resuelve ningún nombre, ni `database`. Causa, fuera del repo: algunos runners `ubuntu-26.04` de `westus2` traen un `outbound-proxy` de GitHub en 127.0.0.2:443 (https://github.com/actions/runner-images/issues/15496), y Docker no puede publicar en 0.0.0.0:443 mientras esté; los cuatro fallos son de `westus2`. Desde #1390 (2026-12-22 10:51 UTC) CI publica solo en 127.0.0.1. Medido hasta el 2026-12-25: 448 arranques del stack en CI, ningún fallo; en una muestra de 160 logs, todos con el overlay y al primer intento, 23 de ellos en `westus2`. #1429 añade `ss -ltnp` al reintento para que un puerto ocupado se vea en el log. Sin probar: los logs no nombran el proceso, la pérdida de red del contenedor reutilizado no se reproduce con Docker 29.10.2 (CI usaba 29.4.2), y los dos fallos de octubre no se han vuelto a leer.
severity: low

**Si vuelve a fallar:** leer primero el arranque original de `php` y la lista de puertos del reintento, no el error de composer.

### DW-79: La guarda «el actor es un usuario con id, si no AccessDeniedException» está copiada en ocho controladores

origin: revisión de #1417 (lectura de la organización y sus miembros), 2026-12-24
location: api/src/Documents/Document/Infrastructure/Controller/{DeclareUploadController,DeclareVersionController,EraseDocumentController,EraseDocumentSeriesController,RescanDocumentController,UploadEvidenceController}.php, api/src/Organization/Organization/Infrastructure/Controller/OrganizationGetController.php, api/src/Organization/Membership/Infrastructure/Controller/OrganizationMemberSearchController.php
reason: los ocho leen `ActorContextFactory::current()` y repiten `if (ActorType::USER !== $actor->type || null === $actor->actorId) { throw new AccessDeniedException(); }`. No se extrae en #1417 porque `make php.lint.credential-proof` lee el orden de los tokens dentro del cuerpo de la acción de los controladores `credential-affecting` (dos de los seis de Documents lo son): mover la guarda a un colaborador cambia lo que ese gate ve y hay que rehacerlo con él delante.
status: done 2026-12-25
resolution: fixed in #1429: `Shared\Access\Infrastructure\Caller::userId()` answers the acting user's id or throws `AccessDeniedException`, and the eight controllers ask it. The collaborator already existed in `Iam/Preferences`, a ninth copy this entry did not count; it was moved, not written again. `CredentialProofPolicy` and its rules are unchanged: the gate still reds on both erase routes when the budget is spent after the proof, when the spend is gone, when `verify()` is gone, and when the spend is replaced by a call on `Caller`.
severity: low

**Para cerrarla:**
- Un único colaborador en `Shared` que devuelva el id del usuario que actúa o lance, usado por los ocho.
- Comprobar antes que `CredentialProofPolicyGateTest` sigue viendo el gasto del presupuesto y la verificación en el orden que exige, y ajustar el gate si la guarda pasa a ser una llamada.


### DW-80: La suite e2e corre contra `next dev`, no contra la build de producción

origin: #1444 (memoria del contenedor `pwa` en CI), 2026-12-28
location: pwa/src/context/shared/dev-tools/domain/isDevToolsAvailable.ts, pwa/src/proxy.ts, pwa/Dockerfile, compose.ci.yaml, .github/workflows/ci.yml
reason: servir la suite desde una build de producción es el estado final correcto: es lo que recibe el usuario y su memoria no crece con las rutas. Medido en #1444: `next build` tarda 42 s con un pico de 1,4 GB, el servidor se queda en 340 MiB durante toda la suite, y 241 de 251 tests pasan sin tocarlos. Nueve de los diez restantes usan `/dev-throw` y `/backoffice/dev-tools/**`, que solo existen con `NODE_ENV !== "production"`, un valor que la build deja fijado; el décimo es `bank-account-evidence-real-api`, que en el Chromium del contenedor cloud lee el nombre de la descarga como `download`: es un rojo local conocido, falla igual en `next dev` y pasa en CI, así que no hay nada que investigar. #1444 no lo hizo porque abrir las dev tools en una build de producción reabre una frontera de seguridad: lo decide el propietario.
status: open
severity: low

**Para cerrarla:**
- Decisión del propietario sobre un flag de build que abra las dev tools en una build de producción, leído por `isDevToolsAvailable()` y `proxy.ts`, con un gate que compruebe que ningún compose ni imagen de producción lo define.
- Una imagen e2e y un overlay de compose de CI que compartan los dos shards. En total, alrededor de una docena de ficheros.
