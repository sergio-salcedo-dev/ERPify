# ADR — Event Store reproducible y proyecciones: el salto de *audit log* a *log replayable*

> **Status:** accepted · **Date:** 2026-06-16 · **Scope:** new subsystem `api/src/Shared/Event/{Domain,Application,Infrastructure}`
> + `event_store` schema (replaces `domain_event`) + `projection_checkpoint` + `bank_count` read model
> + reference projector `BankCountProjection` + bank endpoint and PWA listing.
>
> **Supersedes in part** [`event-driven-architecture.md`](./event-driven-architecture.md): conserva su
> modelo de tres ejes (D1), el invariante "un `DomainEvent` se publica solo por `EventBus`, que solo escribe
> al outbox" y el gate `php.lint.event-bus`; **revisa** la ubicación de los puertos (D2/D6 de aquel ADR) al
> reorganizar todo el backbone bajo `Shared/Event/`. La idempotencia de consumo
> ([`domain-event-handler-idempotency.md`](./domain-event-handler-idempotency.md)) y el eje de auditoría de
> actor ([`audit-activity-log.md`](./audit-activity-log.md)) quedan **intactos** (otros ejes).
>
> Contexto temporal: ERPify **no está en producción** (solo dev/test). Las migraciones se **regeneran desde
> cero** y los cambios incompatibles son gratis. Sin compatibilidad hacia atrás, sin coexistencia de esquemas.

## Contexto

La tabla `domain_event` de hoy es un **audit log a posteriori**: write-only, sin forma de reconstruir el
evento a partir de la fila (`DomainEvent` no tiene `fromPrimitives()`), con `eventId` acuñado dentro del
constructor (reconstruir acuñaría identidad nueva), `occurred_on` como `TIMESTAMP WITHOUT TIME ZONE`, sin
orden global, sin separar tiempo de dominio de tiempo de sistema, y sin costura de versión de esquema. No es
una fuente fiable para reconstrucciones.

El objetivo es un **`event_store` reproducible** (no Event Sourcing completo: el estado sigue siendo
state-oriented por agregado, [`bank-bankaccount-modeling.md`](./bank-bankaccount-modeling.md)) que habilite
replay, reproceso, reconstrucción de proyecciones / read models / índices de búsqueda, auditoría avanzada,
activity timelines, integraciones (CRM/BI/DW/API pública). El **contador de bancos** del listado —`+1` al
crear, `−1` al borrar, reconstruible desde el log— es el **proyector de referencia** que cierra el salto: un
read model derivado por proyección incremental, no por `COUNT(*)`. (Honestidad de arquitecto: para *bancos* un
`COUNT(*)` bastaría; el valor no es el contador, es establecer el patrón **proyector replayable** que usarán
read models reales — `SearchProjection`, `DashboardProjection`, `AccountingProjection`, `InvoiceProjection`.)

## Decisiones

### D1 — `event_store` ≠ `messenger_messages`: ciclos de vida opuestos, no duplicación

Los cuatro conceptos no se solapan; cada uno tiene su mecanismo:

| Concepto | Mecanismo | Ciclo de vida |
|----------|-----------|---------------|
| **Transporte / entrega** | `messenger_messages` (transporte Doctrine) | efímero — fila borrada en el ack |
| **Persistencia de eventos (estado)** | `event_store` | **permanente, append-only, jamás se borra** |
| **Auditoría de actor** | `audit_log` (eje aparte, congelado) | retención por nivel |
| **Replay / reproceso** | leer `event_store` por `sequence` → proyectores | operativo, on-demand |

La duplicación entre log permanente y cola transitoria **es el diseño** (outbox-con-log), no un defecto a
eliminar. Se escriben ambas atómicamente en la misma transacción (D8). Descartado: usar `messenger_messages`
como almacén (borra en el ack); descartado: no tener log permanente y reconstruir desde la cola (imposible).

### D2 — Estructura: `Shared/Event/{Domain,Application,Infrastructure}`

Todo el backbone de eventos se consolida como un **módulo transversal** con su split hexagonal propio, en vez
de esparcirse por `Shared/Domain/Bus/Event` + `Shared/Application/DomainEvent` + `Shared/Infrastructure/{Bus,Messenger,Persistence}`:

- `Shared/Event/Domain/` — `DomainEvent` (base), `EventBus` (puerto), `DomainEventMapper` (puerto).
- `Shared/Event/Application/` — `EventStore`, `DomainEventSerializer`/`Deserializer`, `Upcaster`, `Projector`,
  `ProjectionCheckpointStore`, `ProjectionRunner` (puertos + orquestación).
- `Shared/Event/Infrastructure/` — adaptadores Messenger/Doctrine/DBAL, serializadores, mapper por reflexión.

`Erpify\Shared\…` es siempre importable (gate de aislamiento de contextos). Requiere registrar el módulo en
`deptrac.yaml` (anclas `*domain`/`*application`/`*infrastructure`).

### D3 — Contrato `DomainEvent` endurecido: identidad reconstruible + versión

```php
abstract class DomainEvent
{
    public function __construct(
        private readonly string $aggregateId,
        ?string $eventId = null,                  // inyectable → preserva identidad histórica
        ?DateTimeImmutable $occurredOn = null,    // DateTimeImmutable interno (NO string)
    ) { /* eventId ?? Uuid::generate(); occurredOn ?? new DateTimeImmutable() */ }

    abstract public static function eventName(): string;       // 'erpify.<ctx>.<agg>.<hecho>' — clave estable
    abstract public static function aggregateType(): string;   // 'Backoffice.Bank' — declarado 1× por base de agregado
    public static function eventVersion(): int { return 1; }   // evolución de esquema

    abstract public function toPrimitives(): array;            // SOLO datos de dominio (sin aggregateId/eventId/occurredOn)

    abstract public static function fromPrimitives(
        string $aggregateId, array $body, string $eventId, string $occurredOn,
    ): static;                                                 // `: static`, más preciso que `: DomainEvent`
}
```

`eventId`/`occurredOn` inyectables cierran el **requisito de preservación de identidad** (replay/reintentos/tests
no acuñan identidad nueva). La clave canónica del store y del mapper es `(eventName, eventVersion)` — **nunca el
FQCN** (refactor-frágil). Jubila el `EventHydrator` de tests (el dominio ya reconstruye de verdad). Descartado
`occurredOn` como `string` (degrada el tipado); descartado `eventId` en el constructor sin inyección (rompe la
identidad en reconstrucción).

### D4 — Esquema `event_store`: secuencia como verdad de orden

```sql
CREATE TABLE event_store (
    sequence          BIGINT GENERATED ALWAYS AS IDENTITY,  -- orden global determinista
    event_id          UUID         NOT NULL,                -- UUID v7, identidad estable
    aggregate_id      UUID         NOT NULL,
    aggregate_type    VARCHAR(120) NOT NULL,
    aggregate_version INT          NOT NULL,                -- per-stream (1,2,3…) — informativo, no event-sourcing
    event_name        VARCHAR(190) NOT NULL,
    event_version     SMALLINT     NOT NULL DEFAULT 1,
    payload           JSONB        NOT NULL,                -- toPrimitives(): SOLO dominio
    metadata          JSONB        NOT NULL,                -- objeto al escribir ({} vacío; filas viejas: []); correlation_id, causation_id, actor (futuros)
    tenant_id         UUID         NULL,                    -- la organización del evento; NULL en los que no tienen una
    occurred_on       TIMESTAMPTZ  NOT NULL,                -- tiempo de DOMINIO
    recorded_on       TIMESTAMPTZ  NOT NULL,                -- tiempo de SISTEMA; sin default: el escritor pone clock_timestamp()
    PRIMARY KEY (sequence),
    CONSTRAINT event_store_event_id_uniq UNIQUE (event_id),
    CONSTRAINT event_store_stream_version_uniq UNIQUE (tenant_id, aggregate_id, aggregate_version),
    CONSTRAINT fk_event_store_organization FOREIGN KEY (tenant_id) REFERENCES organization (id),
    -- lista cerrada de los agregados cuyos eventos no son de ninguna organización (D4)
    CONSTRAINT event_store_organization_presence
        CHECK ((aggregate_type IN ('Iam.Identity', 'Iam.Session', 'Shared.Image')) = (tenant_id IS NULL)),
    -- añadidas por migración (D4): objeto, o la lista vacía de las filas viejas
    CONSTRAINT event_store_payload_is_object  CHECK (jsonb_typeof(payload)  = 'object' OR payload  = '[]'::jsonb),
    CONSTRAINT event_store_metadata_is_object CHECK (jsonb_typeof(metadata) = 'object' OR metadata = '[]'::jsonb)
);
CREATE INDEX event_store_aggregate_idx ON event_store (aggregate_type, aggregate_id, sequence);
CREATE INDEX event_store_name_idx      ON event_store (event_name, sequence);
CREATE INDEX event_store_recorded_idx  ON event_store (recorded_on);
```

- **`sequence BIGINT IDENTITY` como PK**, `event_id` UUID v7 `UNIQUE`. Para un log append-only escaneado por
  rango (checkpoint "todo después de N"), el BIGINT gap-aware gana a UUIDv7 en localidad y semántica de offset.
- **`aggregate_version`** se computa al *append* (`MAX(version)+1` por `(tenant_id, aggregate_id)`) y es
  **informativo**: ordena el stream de un agregado para quien lo lea, pero no es control de concurrencia.
  Per-stream replay y agregados event-sourced futuros podrán consumirla, pero antes habrá que serializar el
  *append* (ver la enmienda): hoy dos *appends* concurrentes pueden compartir versión.

  *Enmienda (2026-09-28).* La versión no la serializa nada. Ni el lock: medido el 2026-09-30 sobre
  `git grep -l 'eventBus->publish(' api/src` (25 clases), leyendo si cada `publish` va precedido en su
  transacción de una lectura con bloqueo (`…ForUpdate(` o `lock…(` de un repositorio), 15 clases la toman en
  todos sus caminos, 2 solo en alguno (`LoginAttemptRegistrar::clear()` y `StartSession` sin sesión previa
  correlada) y 8 en ninguno; desde entonces `StartSession` bloquea siempre la identidad que inicia sesión
  (`SessionSubjectLock::holdForAdmission()`, que esa búsqueda léxica no ve; el `SessionRevoked` de una fila correlada de otra identidad
  lo precede el bloqueo de esa fila), así que hoy son 16, 1 y 8 (los siete casos de uso de `Bank`/`BankAccount` y `SendInvitation`) — y es una
  cota superior, porque una lectura con bloqueo no tiene por qué ser la del
  agregado cuyo stream se anexa. Ni el
  índice: `event_store_stream_version_uniq` incluye `tenant_id`, que hoy se escribe siempre `NULL`, y
  PostgreSQL trata los `NULL` como distintos (`NULLS DISTINCT`), así que no impone nada y dos *appends*
  concurrentes pueden registrar la misma versión. Por eso la versión es informativa: el escritor no captura la
  violación ni la traduce (si llegara a producirse, propaga sin traducir) y no hay excepción de conflicto de
  stream ni 409 reintentable. Descartado: recrear el índice con `NULLS NOT DISTINCT` o sin `tenant_id` — sin
  lock en los publicadores solo cambiaría duplicados silenciosos por 409 que nadie espera.
  Descartado también: serializar dentro de `append()` (p. ej. `pg_advisory_xact_lock` por `aggregate_id`) —
  hoy nada consume `aggregate_version` (per-stream replay y agregados event-sourced son triggers futuros), así
  que añadiría contención a cada publicación por un número del que ningún lector depende; es la vía a tomar
  si algún día se quiere el invariante.

  *Enmienda (2026-12-28).* Los eventos de una organización (`OrganizationDomainEvent`, hoy los de `Bank`) escriben
  `tenant_id`, y con eso el índice queda **activo para ellos**. Medido con dos transacciones sobre un mismo stream: el
  segundo escritor espera al primero y muere con 23505, que aborta el caso de uso con un 500. Por eso `append()` toma
  antes un `pg_advisory_xact_lock` por `aggregate_id`, solo en esos eventos: el segundo espera, relee y numera detrás.
  La contención que descartaba la enmienda anterior se reduce a dos escrituras simultáneas del **mismo** agregado, que
  de todos modos compiten por su fila. Descartado: `ON CONFLICT DO NOTHING` sin objetivo y reintentar, porque confunde
  la versión repetida con el `event_id` repetido, que es la idempotencia del log. Descartado: quitar el índice, que es lo
  único que haría visible un escritor que se salte el lock. Para los eventos con `tenant_id` nulo todo sigue como lo
  describe la enmienda de 2026-09-28.

  El log que ya existía se ajusta en la migración que activa el índice: con una sola organización instalada, sus eventos
  de `Bank` reciben esa organización y se renumeran por `sequence`, porque un stream podía guardar versiones repetidas. Es
  una sentencia de migración, no una mutación sancionada de `api/src` (D12). Un evento de `Bank` sin organización es, desde
  entonces, una fila corrupta (`CorruptEventStoreRow`): saltárselo dejaría un total equivocado sin que nadie lo notase.
- **`payload`** y **`metadata`** se escriben siempre como **objeto** JSON (`{}` si están vacíos: un array PHP
  vacío se codificaría `[]`). La coerción es **solo de nivel superior** (`(object)`, como el escritor de
  `audit_log`): un valor anidado conserva la forma que traiga. Ningún lector distingue `[]` de `{}` — `stream()`
  decodifica con `json_decode(…, true)`, donde ambos dan el mismo array vacío, y el anonimizador reescribe el texto
  sin mirar la forma. Las columnas no declaran default — la migración las crea `NOT NULL` sin él. La
  garantía es del escritor **y** del esquema: un `CHECK (jsonb_typeof(…) = 'object' OR … = '[]'::jsonb)` rechaza
  cualquier otra raíz, y `stream()` trata como fila corrupta (`CorruptEventStoreRow`, un 500) un escalar, un
  `null` o una lista no vacía en lugar de leerlos como cuerpo vacío — los eventos sin payload no inspeccionan
  el cuerpo y no lo habrían notado. Una fila así detiene el catch-up de su proyector y, como `catchUpAll()` no
  aísla por proyector, el de los registrados después; el CHECK impide crearlas y una heredada se resuelve
  reparando la fila. Las filas escritas antes de la coerción guardan `[]` y **se aceptan
  sin backfill**: reescribirlas sería otra mutación sancionada (D12) para corregir una forma que nada lee como
  array. Quien consulte cualquiera de las dos como objeto en SQL acota por `jsonb_typeof(…) = 'object'`, nunca
  asume la forma.
- **`tenant_id`** es nullable: lo lleva todo evento de una organización y ninguno de los demás. Es candidato a
  partition key.

  *Enmienda (2026-12-29, el log por organización; decision by director under the owner's delegation).* La base de datos
  sujeta el log a la organización de la conexión (`Version20261229075429`); ningún evento se reescribe.
  - **Quién puede no tener organización es una lista cerrada**, un solo `CHECK`: `Iam.Identity`, `Iam.Session` y
    `Shared.Image` no la llevan nunca y todos los demás siempre. `EventStoreOrganizationConstraintFunctionalTest` la compara
    con las clases de evento en los dos sentidos. Descartado: un `CHECK` por agregado, que acepta por omisión el que nadie
    recordó.
  - **Un tipo sin organización que no está en la lista se rechaza** y la transacción de quien publica falla. Descartado:
    archivarlo como de nadie, porque ninguna organización lo vería y nadie lo sabría. La release siguiente no llega a escribir
    antes que su migración: el contenedor `php` migra antes de servir y los workers esperan a que esté sano. Un volcado
    anterior trae sus restricciones: `restore-prod.sh` vacía la base de datos y lo carga en una sola transacción, porque
    `pg_restore --clean` solo borra lo que el volcado lista, y después ejecuta `up()`. Este se niega, nombrando los agregados, si alguno no
    cumple la lista o si un evento nombra una organización que no existe.
  - **Una política por comando.** Leer muestra las filas de la organización, los nombres que se están proyectando (D6), el
    stream de nadie cuyo id está probado y las filas que nombran a una persona que se está borrando (D12). Anexar acepta una
    fila de la organización en contexto, o de nadie. Reescribir es solo del borrado: sin nadie a quien borrar lanza 42501.
    `DELETE` no tiene ni política ni permiso.
  - **Por qué no una sola, como `audit_log`.** Los operadores del predicado del borrado no son *leakproof*, así que detrás de
    una política solo puede usar los índices GIN la expresión de la propia política. Si esa expresión incluye además la
    organización en contexto, el plan recorre todas las filas de ella. Medido con 1.000.000 de eventos, el borrado de una
    persona pedido por un administrador: **15.047 ms con una sola política, 25 ms con una por comando** (20 ms sin ninguna;
    31 ms con 2.000 organizaciones). Lo fija `EventStoreSubjectAnonymiserPlanFunctionalTest`, con una organización en contexto.
  - **La versión de un stream de nadie** se lee en `append()` dentro de `RowSecurityOrganization::provenBy()` con el
    `aggregate_id` del evento que se escribe, abierto solo para ese `INSERT` y devolviendo la clave que hubiera fuera. Sin
    ella todas serían 1 y la repetición de un `event_id` daría 42501. Descartado: `ON CONFLICT` sin objetivo, que deja la
    versión en 1; mostrar a todos las filas de nadie, que enseñaría a cualquier organización los accesos de los demás.
  - **Quién puede leer un stream de nadie:** `append()` (el máximo de su versión, que no sale de la sentencia), el anonimizador
    durante un borrado y su re-barrido, y `DbalCorrelatedErasureEntries` por la conexión de barrido, desde un comando y una
    tarea programada. Ninguna búsqueda, ruta ni pantalla lee `event_store`: con una sesión iniciada en una organización no se
    alcanza. `TenantContextOwnershipGateTest` fija quién abre cada alcance.
  - **`DbalBankAccountHistory` lee por la conexión de barrido**, porque su pregunta es si una cuenta es de otra organización.
    Solo la usa el comando de borrado; `SweepConnectionHoldersGateTest` lo fija, y el proceso HTTP no tiene esa credencial.
  - Coste, medido a través de la aplicación: mediana de `append()` 1,33 ms con organización y 1,37 ms sin ella.
- **`occurred_on`/`recorded_on` `TIMESTAMPTZ`** y **separados** (dominio vs sistema): catch-up y BI necesitan
  *cuándo se persistió*, no solo *cuándo ocurrió*. `JSONB` (no `JSON`) e indexable. `payload` ⊥ `metadata`.

**Persistencia raw DBAL + schema listener**, no entidad ORM: es un log de infraestructura sin invariantes de
dominio (misma categoría que `handled_domain_event`, [`domain-event-handler-idempotency.md`](./domain-event-handler-idempotency.md)),
y el `IDENTITY` + el subquery de `aggregate_version` chocan con la UoW del ORM. `EventStoreSchemaListener`
(`postGenerateSchema`) lo mantiene schema-aware para que `make db.diff` no lo borre. Particionado por
`recorded_on` **diferido** (trigger: ~50–100M filas o contención); el esquema lo habilita sin romper.

### D5 — Mapper / Serializer / Deserializer / Upcaster

| Pieza | Responsabilidad | Capa |
|-------|-----------------|------|
| `DomainEventMapper` | `(eventName, eventVersion) ⇄ FQCN`; `FQCN → aggregateType`. Clave estable. | puerto en `Domain`, impl `ReflectionDomainEventMapper` (compiler pass que descubre todas las subclases concretas de `DomainEvent`, **falla el build ante colisión de `eventName`**) en `Infrastructure` |
| `DomainEventSerializer` | `DomainEvent → fila`: `toPrimitives()` + metadata de envelope | puerto `Application`, impl `Infrastructure` |
| `DomainEventDeserializer` | `fila → DomainEvent`: mapper → **`Upcaster`** → `fromPrimitives()` | puerto `Application`, impl `Infrastructure` |
| `Upcaster` | `(eventName, fromVersion, payload) → payload'`. Costura de evolución. | puerto `Application`, `NullUpcaster` (cadena vacía) hoy |

La **costura `Upcaster` es obligatoria desde el día 1** aunque su cadena esté vacía: un store "reproducible"
que no puede leer un evento cuyo *shape* cambió no es reproducible. Las implementaciones se escriben cuando
cambie el primer evento; el `payload` viejo **nunca se reescribe**, se transforma al leer.

### D6 — Proyector ≠ Reactor; catch-up por `sequence` con checkpoint

Dos especies de consumidor, **separación dura**:

- **Reactor** (`<Efecto>OnEvento`, p.ej. `SendEmailOnBankChanged`, `RefreshRealtimeOnBankChanged`): efecto
  externo no determinista (email, Mercure, API). **Solo live**, idempotencia por claim (`handled_domain_event`).
  **El replay JAMÁS lo reejecuta** — un rebuild no debe reenviar 10.000 emails.
- **Proyector** (`Projector`): derivación determinista e idempotente de un read model. **Replayable desde
  `sequence` 0.** Se gobierna por **catch-up con checkpoint**, no por delta suelto:

```
ProjectionRunner.catchUp(projectionName):
  SELECT … FROM projection_checkpoint WHERE name = ? FOR UPDATE          -- serializa runs concurrentes
  límite = min(último sequence entregado, suelo más bajo de las transacciones abiertas que han anexado)
  SELECT … FROM event_store WHERE sequence > checkpoint AND sequence <= límite
           AND event_name = ANY(subscribedTo) ORDER BY sequence LIMIT batch
  por cada fila:  deserialize → projector.project(event)
  UPDATE projection_checkpoint SET last_sequence = <última> WHERE name = ?
  COMMIT                                                                  -- read model + checkpoint, atómico
```

El checkpoint (`last_sequence`) hace el catch-up **idempotente y ordenado** en live y en rebuild — el mismo
mecanismo. **Live**: un reactor mínimo (`RunProjectionsOnDomainEvent`) dispara `catchUp` tras cada evento.
**Rebuild**: CLI `event:projection:rebuild <name>` → truncar read model + `last_sequence = 0` + `catchUp`. Un
contador `+1/−1` no es idempotente por naturaleza; el checkpoint es lo que lo hace seguro (nunca se aplica una
`sequence ≤ checkpoint`). Descartado: proyector como handler de delta con idempotencia por claim (frágil — un
evento perdido/duplicado corrompe el contador hasta el rebuild; no ordena).

*Enmienda (2026-12-29, la proyección y las políticas; decision by director under the owner's delegation).* El checkpoint es
uno para todas las organizaciones, así que un catch-up que solo viera la que está en contexto avanzaría por encima de los
eventos de las demás y los perdería. Reproducido: pendientes B, A, B, A, leídos con A en contexto, dan dos filas y el
checkpoint pasa las cuatro. Por eso `DbalEventStore::stream()`, y nadie más, abre `app.projected_events` con los nombres
suscritos durante su única sentencia, y la política de lectura los muestra sean de quien sean.

- **Qué hace legible entre organizaciones al proceso que proyecta:** las filas de `erpify.backoffice.bank.created` (nombre,
  nombre corto y fechas del banco) y `erpify.backoffice.bank.deleted` (payload vacío), con sus `metadata`. Solo llegan al
  proyector, que escribe la fila de la organización del evento.
- **Los nombres salen de los proyectores registrados**, nunca de quien llama. `ProjectedPersonEventGateTest` fija quién abre la
  lectura y rechaza un proyector suscrito a un evento cuyo agregado es una persona según `api/.persistent-transport-policy`.
- Descartado: la conexión de barrido, que una petición no tiene y que no vería la transacción en curso; no proyectar dentro de
  una petición, que quita la reconciliación de D11; un checkpoint por organización, que rompe el orden global.

*Enmienda (2026-12-29, el commit tardío; decision by director under the owner's delegation).* `sequence` se toma al insertar y se
ve al hacer commit. Si una transacción toma la 10, otra toma la 11 y hace commit antes, y un catch-up corre entre las dos, el
checkpoint pasaba a 11 y la 10 no se proyectaba nunca. En una muestra con las clases de la aplicación, diez escritores y un lector durante
12 s: **9.572 eventos perdidos de 17.662 sin el remedio, ninguno de 4.214 con él.** Es una muestra; lo que sostiene el remedio son las
condiciones de abajo.

**El `INSERT` de `append()` toma, antes de numerar el evento, un advisory lock compartido cuya clave es el último `sequence`
entregado (su suelo), y la transacción lo conserva hasta el final. `stream()` lee el último `sequence`, después el suelo más bajo de
las demás sesiones en `pg_locks`, y en otra sentencia la página hasta el menor de los dos** (`DbalEventLogBound`). Un escritor cuyo
suelo no aparece, o ha terminado y sus eventos ya se ven, o no ha insertado y tomará un número mayor. Los suelos no hacen esperar a
nadie. Se apoya en:

- **El último `sequence` sale de `pg_sequence_last_value()`, nunca de un `SELECT` sobre la secuencia.** Para registrarlo en el WAL,
  `nextval_internal()` (`sequence.c`) escribe en la página un número hasta 32 por delante y luego repone el bueno, protegido por el
  lock de la página. La función toma ese lock; un `SELECT last_value` lee la fila sin él. Medido con sesiones en bucle de `nextval`: 368
  lecturas adelantadas de 8,5 millones, de hasta 32. La primera versión de este remedio leía así: con esa carga, 30 suelos malos en
  14.116 eventos, y en la pasada adversarial un evento perdido en cada una de dos ejecuciones; con la función, 0 de 10.262. Ningún test
  puede esperar esa carrera: `EventLogWriterGateTest` rechaza cualquier lectura de la secuencia en `api/src`. Tras un
  `RESTART WITH n` la función no da número y el límite es 0 hasta el siguiente evento: no se lee nada y no se pasa nada.

- **La transacción se ve antes de soltar sus locks.** En `CommitTransaction()` (`xact.c`), PostgreSQL la retira de las que están
  en curso (`ProcArrayEndTransaction`) antes de `ResourceOwnerRelease(…, RESOURCE_RELEASE_LOCKS, …)`.
- **READ COMMITTED**: la página necesita una instantánea posterior a la lectura de los suelos. `read()` rechaza otro aislamiento.
- **El suelo antes que el número, en una sentencia.** El lock es una fuente más de la fila (`CROSS JOIN` de una subconsulta con
  `OFFSET 0`), y PostgreSQL calcula el `IDENTITY` de una fila cuando ya tiene la de sus fuentes. Un test exige que el suelo sea el
  número anterior al del evento, y `EventLogWriterGateTest`, que nada más inserte en el log desde `api/src`.
- **El último `sequence` antes que los suelos, en una sentencia.** La búsqueda de suelos va en un `LATERAL` que se compara con ese
  número, así que no puede empezar sin él. Un test lo lee en el plan.
- **`CACHE 1` en la secuencia**, fijado por `EventLogBoundConditionsFunctionalTest`. `EventLogBoundFunctionalTest` tiene los demás
  casos: secuencia reiniciada, savepoint deshecho, otros advisory locks y otras bases de datos del servidor. Una transacción preparada
  no tiene proceso en `pg_locks` y su suelo cuenta; no hay test, porque el servidor las trae desactivadas.

Coste: ninguna sentencia más al anexar (mediana de ocho rondas, de 1,01 a 1,25 ms) y una por página leída. La página no puede ir en esa
misma sentencia: usaría una instantánea anterior a los suelos. Cada evento toma su suelo aunque su transacción ya tenga uno más
bajo: recordarlo no ahorraría ninguna sentencia y fallaría al deshacer el savepoint del primero. Un rebuild tiene el mismo límite:
lo que siga abierto queda pendiente.

**Un lock por evento hasta el final de la transacción**, y otro por agregado con organización (el turno). La tabla de locks es de todo el
servidor: con 128 por transacción y 100 conexiones, una sola transacción falla con `out of shared memory` cerca del evento 8.700 si
cada uno es de un agregado distinto, y del 17.400 si solo toma suelos. El trabajo masivo confirma por lotes.

**Lo retenido lo proyecta un catch-up cada minuto** (`CatchUpProjectionsMessage`, calendario `maintenance`): su entrega ya pasó y sin él
esperaría al siguiente evento de cualquiera. Mientras tanto, una página abierta antes del tick enseña el número de bancos anterior
hasta el siguiente evento o la siguiente lectura (aceptado: es raro y se corrige al volver a leer; decision by director under the
owner's delegation). El tick no espera: una proyección que alguien tiene cogida (`SKIP LOCKED`) queda para el minuto siguiente.
Esperarla pararía al único worker de los calendarios, y con él la alarma.

**Una transacción que ha anexado y no termina detiene todas las proyecciones.** Si el evento va al worker, ninguna escritura espera. Si
se proyecta dentro de la propia transacción (sesiones, roles, invitaciones), esta conserva además el checkpoint, y las demás que
proyectan así esperan por ella, los inicios de sesión incluidos. Cada cinco minutos se registra un `error` si la más antigua lleva
más de cinco, con su proceso. PostgreSQL enseña esa edad
solo para las sesiones del mismo rol, así que una del propietario detiene las proyecciones sin aviso. No hay
`idle_in_transaction_session_timeout`: cortaría también a quien trabaja fuera de la base con una transacción abierta.

Descartado:
- **Guardar el id de la transacción y parar en el `xmin` de la instantánea.** Pierde más: el id se asigna en la primera escritura y la
  `sequence` después, así que la 11 puede ser de una transacción anterior a la de la 10 (19.103 perdidos de 24.652, en SQL). Ordenar
  por (transacción, `sequence`) lo evita e invierte los eventos de un agregado: reproducido, `deleted` antes que `created`. Además, un
  dump restaurado en otro servidor trae ids de otro contador.
- **Un lock exclusivo al anexar**: con 20 ms de trabajo tras el evento y 32 clientes, 724 ms de mediana frente a 23.
- **Esperar a que se llene el hueco**: un rollback deja uno para siempre, así que pide un plazo a ojo.

**La imagen anterior no toma suelo**, y lo que anexe mientras convive con esta puede perderse todavía. Lo perdido, entonces o antes, vuelve
con `event:projection:rebuild --all` cuando ya no quede ninguna; está en la guía de despliegue y no en una migración, que corre antes de que paren.

### D7 — `bank_count`: el proyector de referencia

```sql
CREATE TABLE bank_count ( organization_id UUID PRIMARY KEY REFERENCES organization (id),
                          total INT NOT NULL DEFAULT 0, updated_at TIMESTAMPTZ NOT NULL );
```

`BankCountProjector` (`subscribedTo = [bank.created, bank.deleted]`): `created → total+1`, `deleted → total−1`, en la
fila de la organización que nombra el evento, nunca la del contexto: un rebuild no tiene petición detrás.
Read endpoint `GET /api/backoffice/banks/count` → `{ "total": N }` servido **desde el read model** (no
`COUNT(*)`). El listado PWA de bancos muestra el total desde ese endpoint. Rebuild verificable: truncar
`bank_count`, `rebuild`, el total de cada organización cuadra con su `COUNT(*)` de `bank` — prueba viva de reproducibilidad.

**Read model raw DBAL + schema listener, no `#[ORM\Entity]`** (mismo criterio que el log en D4, otra categoría):
una proyección es estado **derivado y desechable**, no un agregado — marcarla `#[ORM\Entity]` la disfrazaría de
concepto de dominio (en este repo `#[ORM\Entity]` ⇒ entidad de dominio, y el read model vive en
`Application`/`Infrastructure` `Projection`, no en `Domain/Entity`). Además el write del read model **debe
commitar en la misma transacción** que el `advance` del checkpoint (D6): `DbalBankCountReadModel` inyecta la
conexión DBAL **default** y un upsert `INSERT … ON CONFLICT (organization_id) DO UPDATE SET total = total + :delta` que
resuelve *insert-or-increment* y el seed-clamp-a-0 en una sola sentencia atómica, uniéndose a esa transacción sin
pasar por la UoW del EM. Con una entidad ORM habría que orquestar el `flush()` en el punto exacto, mezclar
escrituras ORM-managed y DBAL-managed en una transacción, y un `total += 1` en PHP sería read-modify-write — todo
coste sin beneficio para una fila que es un número (la hidratación/DQL/change-tracking del ORM no compran nada aquí).
`BankCountSchemaListener` (`postGenerateSchema`) la mantiene schema-aware para que `make db.diff` la genere y no
la borre — la gestión de esquema vía migración **sin** acoplar la proyección al ORM. Mismo patrón que el resto
del backbone (`event_store`, `projection_checkpoint`, `handled_domain_event`: todos raw DBAL + schema listener).
Descartado `#[ORM\Entity]`; se reevalúa en el trigger (h): si la proyección deja de ser un contador y
se vuelve un read model **multi-fila consultable/ordenable/paginable/serializable** (p.ej. `SearchProjection`,
`DashboardProjection`), ahí sí pesa una entidad ORM de lectura vs. un repositorio de lectura dedicado — lo
dispara la *forma de consumo*, no la incomodidad de no tener entidad.

### D8 — Convivencia con Messenger: entrega viva intacta, relay externo aguas abajo

La escritura sigue siendo **atómica** (D3 del ADR anterior): el caso de uso envuelve `save()` + `EventBus.publish()`
en una transacción; commitan juntos la fila del agregado, el `INSERT` en `event_store` (vía `PersistDomainEventMiddleware`
→ `EventStore.append`) y el `INSERT` del transporte Doctrine (`messenger_messages`). Messenger queda **igual** como
entrega viva (worker, retries, `failed` transport). Un broker externo / BI / DW / CRM / API pública va en un
**relay futuro aguas abajo del `event_store`** (lee por `sequence`, checkpoint por sink) — nunca un publish
directo (un `send` de red no se une a la transacción de DB y reintroduce el dual-write). El `sequence` es la
primitiva que mantiene abierta esa evolución (y un eventual Pattern-1 log-as-queue) sin retrabajo.

**Contrato de fallo de `publish()`:** la excepción de `MessageBusInterface::dispatch`
(`Symfony\Component\Messenger\Exception\ExceptionInterface`) **propaga sin capturar** — al ir dentro del
`wrapInTransaction`, aborta también el `save` del agregado (sin dual-write) y llega al handler RFC 9457 global
→ 500. El tipo de framework **muere en el adaptador** (`SymfonyMessengerEventBus`, documentado con `@throws`);
el puerto `EventBus` no declara throws, así que la capa Application no se acopla a él (ni necesita propagar la
anotación a `BankCreator`/`Updater`/`Deleter`). Descartado tragarlo (reintroduce el dual-write); descartado
envolverlo hoy en una excepción de dominio (`EventPublishingFailedException`): con un único adaptador
productivo y cero callers que capturen el fallo, el envoltorio no se gana el mantenimiento (Regla de Tres). Se
gradúa con el trigger (g).

### D9 — Metadata de trazado preparada, no implementada

`metadata` reserva `correlation_id` y `causation_id` (qué evento/comando causó este — lineage para debugging y
BI a 10 años). **`causation_id` se documenta hoy y se puebla cuando existan process managers multi-agregado**;
`correlation_id` cuando exista un id de request estable (lo comparte con el eje de auditoría de actor). Pueden
promoverse de `metadata` JSONB a columnas indexadas cuando una consulta de trazado lo pida. No se inventa hoy
el cableado (CLAUDE.md: nada especulativo) — solo el hueco en el sobre.

*Amendment — `correlation_id` is now written.* The stable id D9 waited for exists on both sides of the queue
([`event-driven-architecture.md`](./event-driven-architecture.md) D8), so `PrimitivesDomainEventSerializer`
writes `metadata.correlation_id`: the id of the unit of work that published the event. No schema change — it
is the key this decision reserved, in the column that already exists. The worker's re-append on consume is
absorbed by `ON CONFLICT (event_id) DO NOTHING`, so the value is the publisher's and is never rewritten. Rows
appended before this carry no key and are not backfilled (the log is append-only; D12's sanctioned set is
unchanged). The value names an act, never a person, so the erasure predicate of the subject anonymiser cannot
match it; the statement drops the key from every row it does rewrite (D12). `causation_id` stays reserved.

The column was already indexed, and that index stops being empty: `event_store_metadata_uuids_idx` (GIN over
`event_store_uuids(metadata)`, created for the erasure predicate of D12) held nothing while `metadata` was `{}`
and now takes one posting per append. Measured on PostgreSQL 19 over a seeded 200 000 rows, five alternating
rounds of 20 000 appends with both GIN pending lists flushed inside each round: **178 µs per row with `{}`
against 213 µs with a correlation id** at the median (minimum 125 against 136), on a machine shared with other
suites, so the difference is of the order of 10 to 35 µs per append and inside the spread between rounds. The
index reached 15 MB at 400 000 rows, 300 000 of them correlated, beside 21 MB for the payload index and 87 MB of
heap. Accepted as it stands: an append already pays the payload index and five B-trees. What would reopen it
is an append-heavy aggregate for which that index shows up in a profile; the remedy then is to leave
`correlation_id` out of the indexed expression, since no erasure ever looks for it. No tracing query reads the
index today — a lookup by correlation id would need an expression of its own.

### D10 — Payload content: state event by default, delta only when a consumer needs the diff

A domain event carries the data of the change it represents, and different actions carry different fields
(`BankCreatedDomainEvent` ≠ `BankDeletedDomainEvent`). Two shapes answer "what data": a **state event** (full
snapshot of what the action affected, self-contained) vs a **delta/intent event** (only what changed, or the
bare fact). The default here is the **state event**; the discriminator for leaving it is *a real consumer that
asks "what changed?"*.

- **State by default is what reproducibility (D6/D7) needs.** A `Projector` replaying from `sequence` 0 must
  rebuild the read model from the `payload` alone — a state event lets it do so without reading prior aggregate
  state (which, mid-rebuild, may not exist). It is also self-contained for any future sink (D8) and byte-stable
  in the store. A delta event would force every projector to hold the prior state, coupling the log's readers to
  live aggregate state and defeating replay.
- **Envelope ⊥ payload — already the contract (D3/D4).** `aggregateId`/`eventId`/`occurredOn` live in the
  `event_store` row, **never** in `toPrimitives()`; the payload carries only domain state.
- **Lived shape.** `BankCreatedDomainEvent`/`BankUpdatedDomainEvent` carry the full `BankSnapshot`;
  `BankDeletedDomainEvent` carries an **empty payload** (the id is in the envelope row) — the canonical "the
  action only needs the id" case. `BankUpdatedDomainEvent` is a full snapshot *by design*, not a delta: its only
  consumer, `RefreshRealtimeOnBankChanged` (Mercure), pushes the whole new state to the client — a delta would
  force it to re-read the aggregate to recompose the view. Fat is justified **by the consumer that exists**, not
  by inertia.
- **Shared shape → shared value object, not a supertype.** When two events share a payload shape (`BankSnapshot`
  across created/updated), share the VO; a supertype *over events* would couple their schemas and threaten the
  byte-stability the store depends on.
- **Security (repo checklist).** No secrets, no client-editable audit fields in the payload; the snapshot must be
  state already public to its consumers.

Discarded: **fat by inertia** — a snapshot whose fields no consumer's shape needs is byte-bloat; name the
consumer or trim it. Discarded: **thin/delta by default** — breaks replay self-containment (D6) and the rebuild
guarantee (D7). Discarded: a speculative global `changedFields` on every event — YAGNI; it is added to *the one
event* whose consumer needs the diff, when that consumer exists (trigger (i)).

### D11 — Catch-up live "tonto": `catchUpAll()` por evento, no filtrado por suscripción

`RunProjectionsOnDomainEvent` dispara `ProjectionRunner::catchUpAll()` tras **cada** evento entregado, y
`catchUpAll()` recorre **todos** los proyectores registrados abriendo, por proyector, su propia transacción con
`lockAndRead()` sobre `projection_checkpoint` (`INSERT … ON CONFLICT DO NOTHING` + `SELECT … FOR UPDATE`) —
aunque el proyector no esté suscrito al evento entregado. El `stream()` interno **ya va filtrado por
`subscribedTo()`** (barato, casi siempre vacío): el coste del fan-out **no es el barrido**, sino las *N*
transacciones + *N* locks de checkpoint, serializados en el worker único.

**Se mantiene el diseño tonto.** El firing es deliberadamente ignorante del evento entregado: la corrección
(orden, exactly-once) vive en el checkpoint del runner (D6), no en el disparo; y al releer el `event_store`
**permanente** —no el mensaje— una entrega perdida o duplicada se reconcilia en el siguiente run (auto-sanación).
Filtrar por suscripción cambiaría el firing de "reconcilia todo" a "reconcilia solo lo entregado".

**Medición que lo respalda (argumento de coste, CLAUDE.md acepta el análisis de complejidad como medición).** Con
*N* proyectores el coste por evento es *N* transacciones + *N* locks de checkpoint. Hoy **N = 1**
(`BankCountProjector`, único `Projector` registrado): el fan-out es exactamente **1 transacción + 1 lock**, el
**suelo irreducible** —avanzar el único proyector con garantía exactly-once exige abrir una transacción y bloquear
su checkpoint—, luego el sobrecoste sobre el trabajo necesario es `(N−1) = 0`. No se corre un benchmark de runtime
porque a `N = 1` no hay fan-out que medir, y sintetizar *N* proyectores para medirlo sería infra especulativa
(YAGNI). El coste escala con el **número de proyectores**, no con el trabajo real del evento — por eso el trigger
es *cuántos proyectores*, no *cuántos eventos*.

**Alternativa descartada hoy (se gradúa en el trigger (k)):** pasar el `eventName` entregado al runner y filtrar
los proyectores por `subscribedTo()` **antes** de abrir su transacción de catch-up. Evita la transacción + lock en
los proyectores no afectados (el coste dominante). Coste: pierde la auto-sanación de un proyector recién añadido o
con backlog (dejaría de ponerse al día con eventos ajenos), así que exigiría **conservar un catch-up completo
periódico fuera del hot path** y medir contención real sobre `projection_checkpoint` antes de decidir. Con un solo
proyector esa maquinaria es puro coste sin beneficio.

**Trigger (l) — aislar el fallo por proyector.** `catchUpAll()` es un `foreach` sin `catch`: una fila que lanza
detiene el catch-up de su proyector y el de los registrados después, y —sin enrutar el evento— aborta la escritura
del que publica (D4, «falla ruidosamente»). Con **N = 1** no hay proyector posterior al que proteger y el `CHECK`
de `event_store_*_is_object` impide crear la fila corrupta que lo disparaba, así que hoy aislar no cambia ningún
resultado. Se reabre al **registrar el segundo `Projector`**, y entonces la decisión es real: capturar por
proyector y seguir **con log de error y alarma** —sin ellos una proyección obsoleta nadie la ve— o mantener el
fallo ruidoso. Dos costes a pesar antes de capturar: el fallo pasa de un 500 visible a lectura obsoleta
silenciosa, y desde un caso de uso síncrono cada límite del runner es un savepoint dentro de la transacción del
llamante, de modo que tragar la excepción confirmaría una escritura cuya proyección no se aplicó. Descartado hoy:
añadir el `catch` ahora, por ser una abstracción para un solo llamante que además degrada el fallo ruidoso.

### D12 — `event_store` es append-only **con un conjunto cerrado de mutaciones sancionadas**: el borrado GDPR

`PersistDomainEventMiddleware` escribe **todo** evento despachado **antes** de que Messenger decida transporte,
así que ocurre con `async`, con `sync` y sin enrutar. Para los eventos cuyo agregado **es una persona**, el
`aggregate_id` **es** el id real del sujeto; y `SessionStarted`, `SessionRevoked` y los seis `Invitation*` lo
llevan además en el `payload`. Nada en la cadena de erasure toca esta tabla, de modo que el identificador de una
persona **sobrevive a su propio borrado, para siempre**. Eso es incompatible con la regla de que toda referencia
persistida a una persona —y el `aggregate_id` de un evento cuyo agregado **es** una persona lo es, aunque
`api/.person-reference-policy` solo alcance columnas de entidad— tiene un dueño de borrado que la ejecuta
(`api/.person-reference-policy`, CLAUDE.md → «Persisting a person's id»).

**Decisión: el log deja de ser estrictamente inmutable y pasa a ser _append-only con un conjunto cerrado de
mutaciones de primera clase_ — hoy exactamente una sobre `event_store`, cinco sentencias en cuatro ficheros entre
los dos logs, cerradas por el gate descrito más abajo (§ «Qué cierra el conjunto»).** Es la misma forma que
[`audit-activity-log.md`](./audit-activity-log.md) ya adoptó para el log hermano de PII, y **no introduce un
principio nuevo**: lo extiende al log de negocio.

**La política.** Al ejercerse el derecho de supresión, un **único `UPDATE` parametrizado** reescribe el
identificador del sujeto con **un UUID aleatorio nuevo acuñado en el borrado** —sin valor original, sin tabla de
mapeo, sin derivación determinista—, **en la columna y en el TEXTO SERIALIZADO de `payload` y `metadata`,
por coincidencia de valor y sin distinguir mayúsculas**, dentro de la transacción que
`FulfilIdentityErasure` ya posee. Es idempotente por construcción: una segunda pasada no encuentra nada.
Esa idempotencia es lo que permite repetirlo: durante la hora siguiente al borrado, `ResweepErasedSubjects`
vuelve a pasar el mismo `UPDATE` cada cinco minutos, con un pseudónimo propio de cada tick, para reescribir lo
que una petición en vuelo haya añadido tras el borrado (`audit-activity-log.md`, D4.2). No es una mutación
nueva: el conjunto sancionado no cambia.

*Amendment (2026-12-29).* The same statement takes one organization when somebody leaves it and keeps their account:
`tenant_id` joins its `WHERE`, and the rows of any other organization, and of none, keep the id
([`tenancy-model.md`](./tenancy-model.md), D22).

**Por qué el borrado es por coincidencia de valor y no por enumeración de eventos.** Un `WHERE` sobre el id del
sujeto alcanza **todo evento** que lo contenga, presente y futuro, sin que ningún productor tenga que acordarse
de nada. Cualquier mecanismo preventivo —que el id nunca llegue a escribirse— depende de la memoria de quien
añada el próximo evento, y para ser fiable necesitaría **su propio gate**: más maquinaria para una garantía más
débil.

*Enmienda (2026-08-04, al implementarlo).* Esta frase decía «en las **claves** de `payload`», y se
contradecía con la decisión de borrar **por valor** que el propio párrafo siguiente fija: enumerar claves es
una declaración que solo se comprueba a sí misma —quedaría verde justo sobre los eventos que nadie recordó
listar—, y ya hay dos nombres distintos (`invitedUserId`, `userId`) garantizados por un trait compartido. Se
amplía además a `metadata`, que no guarda ningún id de persona (hoy solo `correlation_id`), porque la garantía de este anonimizador está definida
sobre la FILA y no sobre una lista de columnas recordada: cubrir la tercera **retira una excepción** en vez de
añadir responsabilidad, y como el predicado es por valor, mientras la columna no guarde un id de persona la
sentencia no reescribe nada. Coste de ejecución: cero (misma sentencia, mismo viaje). La razón **no** es que
D9 reserve la columna para un actor: el cuerpo de D9 reserva `correlation_id` y `causation_id`, que
identifican un evento y una petición, no a una persona. Dicho eso, el bloque de esquema de este mismo ADR
apunta un `actor` futuro, y ese sí sería un id de persona — de modo que cubrir `metadata` no es solo higiene,
es anticiparse a un campo ya previsto.

*Enmienda (2026-08-04, tras la lectura hostil).* La garantía de arriba se estrecha, y hay que decirlo en vez
de dejarla escrita más ancha de lo que el código entrega: la sentencia alcanza todo evento que contenga el
identificador **de un sujeto cuya condición de persona estableció el caso de uso de borrado** —en concreto,
cuya fila de identidad estaba viva—, no de cualquier UUID que se le pase. El motivo es que el predicado por
valor no distingue clases de agregado: es lo que le permite alcanzar cualquier evento y, con la misma
indiferencia, reescribir el stream entero de un banco si alguien teclea su id, de forma irreversible (D4 veta
la tabla de mapeo que lo desharía) y silenciosa (la rama del id ausente se decide después del commit). La cota
vive en `FulfilIdentityErasure`, no en el SQL ni en el módulo compartido: clasificar personas es conocimiento
del contexto que las posee, la misma asignación que
[`audit-activity-log.md`](./audit-activity-log.md) D4 hace para el eje de recurso. La prohibición de enumerar
queda intacta — la sentencia no cambia. Lo que se acota es *cuándo* corre, nunca *qué* casa.

**Los dos ejes se cierran juntos, y no es un detalle de alcance.** Una implementación que solo reescriba
`aggregate_id` deja `SELECT aggregate_id FROM event_store` en verde mientras el id sigue vivo en el `payload` de
la fila contigua — una declaración cuya única evidencia es la mitad que eligió mirar.

*Enmienda (2026-08-07, al cerrar el residuo de invitación).* El inventario de arriba deja de describir a los
seis `Invitation*`: su `aggregateId` pasa a ser el `invitedUserId` y su `payload` queda vacío, de modo que
migran del eje de payload al eje de columna. El motivo **no** es de borrado —esta política los alcanzaba por
las dos vías— sino que su `aggregate_id` era el **selector** del enlace de aceptación, y este log no caduca:
lo prohíbe el corolario de I-1 de [`administrative-recovery-channel.md`](./administrative-recovery-channel.md).
Consecuencias que esta decisión hereda y conviene tener escritas:

- Los seis suben a `eventVersion` **2**. Una fila v1 ya no resuelve clase en `ReflectionDomainEventMapper` y
  **falla ruidosamente al leerse**, que es lo correcto: su `aggregate_id` significa algo que la clase ya no
  significa, y ningún upcaster puede repararlo — un upcaster transforma el `payload` y nunca ve la columna.
  **No se migran filas históricas**; siguen conteniendo selectores y esta política las alcanza igual.
- El sujeto de esos eventos pasa a compartir el eje de `aggregate_id` con sus eventos de `Iam.Identity` y con
  los dos revokes masivos de sesión, así que un borrado los mueve **todos al mismo seudónimo**: comparten una
  sola secuencia de versiones —informativa, no garantizada por índice alguno (enmienda de 2026-09-28 en D4)—
  bajo un único `aggregate_id`, y separarlos dispersaría un stream coherente.
- `AcceptInvitation` publica eventos claveados por el usuario mientras sostiene los locks de la fila de la
  invitación y de la identidad. Aun así `aggregate_version` es informativo (enmienda de 2026-09-28 más arriba):
  ese UNIQUE es inerte mientras esos eventos escriban `tenant_id` `NULL`, y el día que dejen de hacerlo los cubre el
  lock de la enmienda de 2026-12-28.
- **El radio de explosión de ese «falla ruidosamente», dicho antes de que alguien lo descubra.**
  `ProjectionRunner::project()` llama al deserializador **sin `catch`**, y `RunProjectionsOnDomainEvent` llama
  a `catchUpAll()` también sin `catch`, disparado por *todo* `DomainEvent` y —para los eventos de `Iam` sin
  enrutar— **dentro de la transacción de escritura de quien publica**. Así que el día que un proyector se
  suscriba a `erpify.iam.invitation.*`, o que un `event:projection:rebuild` reproduzca desde la secuencia 0,
  cada fila v1 sin migrar aborta esa escritura, no solo el proyector: no hay salto, ni dead-letter, ni
  upcaster que la repare. **Hoy es inalcanzable y está medido**: `BankCountProjector` es el único `Projector`
  del árbol y `stream()` filtra por `event_name`, así que esas filas nunca se devuelven. Suscribir un
  proyector a esos nombres exige tratar antes las filas v1.

*Enmienda (2026-12-29, el borrado detrás de las políticas).* El conjunto no crece. La sentencia corre dentro de
`reachingRowsNaming([sujeto, seudónimo])`, que abre las filas que nombran a la persona en cualquier organización y en
ninguna (D4). Fuera de un borrado la política de `UPDATE` lanza en vez de responder cero filas: la imagen anterior, que no
nombra a nadie, daría a la persona por borrada con su id todavía en el log.
La fila escrita tiene que nombrar a alguien del borrado, y una cuyo `correlation_id` fuera el id de la persona
se quedaría sin nombrar a nadie al perder la clave: 42501 y el borrado entero deshecho. Ningún camino la produce hoy, porque
`CorrelationIdListener` acuña el id e ignora la cabecera; una fila importada o escrita a mano sí puede serlo. Ahí la sentencia deja el
seudónimo en vez de quitarla; no es el id de ninguna petición y `DbalCorrelatedErasureEntries` no lo cuenta. Descartado:
relajar la comprobación de la política, porque la fila nueva también pasa por la de lectura, que tendría que mostrar todos los
eventos a cualquier sentencia de un borrado.

**Alternativas descartadas:**

- **Crypto-shredding del `aggregate_id`.** No aplica: una clave indexada no se cifra. Y es **peor que
  inaplicable** — el keystore indexa por la cadena de scope y `destroy()` **conserva la fila**, así que un scope
  por sujeto dejaría el id real ahí para siempre: un no-op con pasos extra.
- **Tabla de correspondencia `id real → seudónimo`.** Vetada por D4 de [`audit-activity-log.md`](./audit-activity-log.md).
- **Derivación determinista del seudónimo.** Vetada por el mismo D4, explícitamente.
- **Que el `aggregate_id` nazca como sustituto** (un `event_stream_id` propio en la fila del sujeto, que muere
  con ella). Es la alternativa seria, y pierde por alcance: **no toca el eje de `payload`**, luego necesitaría
  esta misma política igualmente; exige migración, todo constructor de evento y un gate propio; y obligaría a
  reinterpretar la prohibición de crosswalk para el caso de una columna. *Se reevalúa si se activa el trigger de
  abajo.*
- **No persistir esos eventos, o partir la tabla.** No persistirlos destruye la **única** traza de suspensión,
  desactivación, cambio de rol y bloqueo — de la que depende hoy la regla que exige degradar a un administrador
  antes de borrarlo. Una segunda tabla borrable exige un `stream()` que una dos orígenes preservando una
  `sequence` monótona única para un solo checkpoint: estrictamente más caro para el mismo resultado.

**Qué empeora, y la regla que lo acota.** El replay deja de ser **históricamente reproducible**: tras un borrado,
reproyectar produce un identificador distinto del emitido. Hoy es inocuo —ningún proyector lee `aggregate_id`—,
pero el día que un proyector claveara un read model de persona por esa columna, un rebuild post-borrado lo
re-clavearía **en silencio**. **Regla, no código: un proyector nunca clavea un read model de persona por el
identificador real.** Sigue siendo una regla y no un gate, porque ninguno la comprueba: lo medido el
2026-08-04 es que hoy no puede violarse por accidente —existe **un** `Projector` en el árbol y ninguno lee
`aggregate_id`—, y que `make php.lint.person-reference` obligaría a un read model de persona **con entidad
Doctrine** a clasificar su columna `Types::GUID`, a declararla con `#[PersonSubjectReference]` y a dotarla de
un `PersonReferenceSource`. Eso es un control **adyacente**, no el de esta regla: fuerza a que la columna
tenga dueño de borrado, nunca a que el proyector no la clavee por el id real, ni detecta el re-claveado tras
un rebuild. Un read model que pase ese gate sigue expuesto al fallo que este párrafo describe. Los docblocks
que decían «append-only» a secas dicen «append-only, con un conjunto cerrado de mutaciones sancionadas»,
como ya hace `audit_log`.

**Qué cierra el conjunto: un gate, sobre las dos tablas a la vez.** El conjunto tiene **cinco sentencias en cuatro
ficheros** entre los dos logs —este `UPDATE event_store` (`DbalEventStoreSubjectAnonymiser`), los dos `UPDATE
audit_log` de los ejes actor y recurso, y el `DELETE` de la poda de [`audit-activity-log.md`](./audit-activity-log.md)
D4 y su `UPDATE` que vacía `ip`/`user_agent` de las filas exentas—, y
`SanctionedLogMutationGateTest` los declara como constante y exige **igualdad** con lo que `api/src` emite:
cualquier `UPDATE`, `DELETE`, `TRUNCATE`, `MERGE` o upsert (`INSERT … ON CONFLICT … DO UPDATE`) nuevo sobre
cualquiera de las dos tablas lo pone rojo nombrando el fichero, y también la desaparición de un miembro, que es
la dirección que impide que un extractor roto dé el verde más limpio posible. Ampliar el conjunto es, por tanto,
un diff visible a ese gate además de una decisión en el ADR de la tabla. El motor
(`api/tests/Support/SanctionedLogMutations.php`) tokeniza, une literales concatenados con `.`, resuelve
constantes `self::`/`static::` del mismo fichero y lee heredocs y la API `->update()`/`->delete()` de DBAL;
`SanctionedLogMutationRulesGateTest` lo falsifica sobre fuente sintética.

**Lo que un verde no prueba** —las formas de SQL que el motor no reconstruye, el SQL fuera de `api/src`
(migraciones, tests: el purgador de fixtures trunca legítimamente), los escritores del lado de la base de datos
y la corrección de cada miembro— se enumera en **un solo sitio**, la cabecera de `SanctionedLogMutationGateTest`,
y `SanctionedLogMutationBlindSpotGateTest` fija los puntos ciegos del motor para que la lista no prometa menos de lo
que el motor ve. **La dirección segura es la del rojo**: un literal de `src` que se lea como una mutación pone el
gate en rojo, y su mensaje lo advierte para que un falso positivo no se tome por un cambio de política.
`AuditPruneStatementGateTest` se conserva porque fija las cláusulas de la poda, que este gate no lee.

**Por qué el gate no esperó a una segunda mutación sobre `event_store`.** El trigger que se escribió para él
—la primera propuesta de una segunda mutación sobre cualquiera de las dos tablas— ya había saltado al
escribirse: `audit_log` tenía entonces tres, todas anteriores a esa frase. Esperar habría sido esperar a algo
que ya había ocurrido.

*Enmienda (2026-12-25, la clave de correlación; decision by director under the owner's delegation).* El mismo
`UPDATE` quita además `correlation_id` de `metadata` en cada fila que reescribe: un evento que nombra a la persona
llevaría, junto a su seudónimo, el id que los logs guardan junto a la ruta de la petición
([`audit-activity-log.md`](./audit-activity-log.md) D4). El predicado no cambia. Un evento que no la nombra pero cuya
petición la lleva en la ruta se guarda ya sin la clave (`StoredUncorrelated`: hoy, la liberación de una imagen).
**Una mutación de una sola vez, fuera del conjunto:** `Version20261225085431` quita la clave de las filas que un
borrado ya había reescrito —las que nombran un seudónimo que consta en la evidencia— y de las liberaciones de imagen
anteriores. No amplía el conjunto sancionado: no es un camino de la aplicación, completa sobre filas viejas lo que la
sentencia sancionada hace sobre las nuevas, y su repetición manual es la reparación de
[`deployment-guide.md`](../deployment-guide.md), *Rollback*.
**Queda sin decidir:** los demás eventos que no nombran a la persona, como el `bank.updated` que causó, conservan su
id. Medido: tras borrar a quien creó, editó y dio de baja un banco, sus tres eventos siguen correlacionados y las filas
de auditoría de esos actos ya no; se emparejan por recurso y por milisegundos, no por clave. Alcanzarlos exige otra
sentencia, con otro predicado: ampliar el conjunto es del propietario, y consta en `PRODUCTION_SECURITY_CHECKLIST.md` §7.

*Enmienda (2026-10-23, el predicado y su índice).* La sentencia sancionada no cambia de miembro ni de `SET`;
cambia su `WHERE`. `col::text ILIKE '%id%'` era un scan secuencial del log entero (medido: ~3 s a 1M de filas),
y pasa a ser `event_store_uuids(col) @> ARRAY[CAST(:id AS uuid)]`, con un índice GIN sobre esa misma expresión
en `payload` y en `metadata` (`event_store_payload_uuids_idx`, `event_store_metadata_uuids_idx`).
`event_store_uuids(jsonb) RETURNS uuid[]` (`IMMUTABLE STRICT PARALLEL SAFE`) recoge **toda** ventana de 36
caracteres con forma de UUID del texto serializado, **solapadas incluidas**, sin duplicados y ordenadas. Toda
ventana así cae dentro de un tramo maximal de `[0-9a-fA-F-]`, y dentro de él es los 8 últimos caracteres de un
grupo separado por `-`, tres grupos de exactamente 4 y los 12 primeros del siguiente; la función saca esos tramos
una vez, los parte por `-` y lee cada secuencia así, en una sola pasada lineal. La clase de caracteres escribe las
dos cajas en vez de usar el flag `'i'`, cuyo significado dependería de la colación y no casa con `IMMUTABLE`.
La función se crea con `CREATE OR REPLACE` y los índices con `IF NOT EXISTS`: `doctrine:schema:drop
--full-database` no borra funciones, y sin idempotencia un `migrate` posterior falla con «already exists».
`make db.drop` las borra aparte; quien ejecute el comando a mano, no.
El contrato es `col::text ILIKE '%id%'` ⇔ `event_store_uuids(col) @> ARRAY[id]` para todo id válido, en
claves y valores, a cualquier profundidad y con cualquier caja; por eso el borrado sigue siendo **por valor** y
nada de lo de arriba se estrecha. Medido a 1M de filas con la función final: misma selección que `ILIKE`;
`UPDATE` 3,4 s → 9–144 ms; índice de 138 MB; 50k inserts pasan de 1,7–5,7 s a 8,9–12,0 s (ruido alto entre rondas,
entre ×2 y ×7).
Lo fijan tres tests distintos: la equivalencia de conjuntos sobre un corpus
adversarial (`EventStoreSubjectPredicateEquivalenceFunctionalTest`), la existencia y forma de la función y los
índices (`EventStoreUuidIndexSchemaFunctionalTest`, porque DBAL no introspecciona un índice de expresión —
`attnum = 0` en `pg_attribute`— y `schema:validate` sigue verde sin ellos; la migración es su dueña) y el plan
(`EventStoreSubjectAnonymiserPlanFunctionalTest`, sobre una población sembrada y con `ANALYZE`).

- *Descartado: `regexp_matches(…, 'g')` sobre el patrón de UUID como extractor.* Reanuda tras el final de cada
  coincidencia, así que un UUID que empieza dentro de otra ventana con forma de UUID se pierde y la equivalencia
  se rompe en silencio (el corpus lo incluye y esa variante lo pone rojo).
- *Descartado: `regexp_instr` reanudando en `pos+1`.* Exacto, pero cuadrático: cada vuelta vuelve a recorrer el
  texto desde el principio. Medido: 8,9 s por insert con un documento de 147 KB, y lo mismo con un tramo hostil
  de 90k caracteres hex/guion; la versión por tramos tarda 2–19 ms en esos mismos casos.
- *Descartado: índice trigram (`pg_trgm`) sobre el texto.* Mismo resultado de selección, pero 425 MB de índice
  y inserts ×7,8.
- *Descartado: aceptar el scan y documentarlo.* El borrado corre en la transacción del caso de uso y se repite
  cada cinco minutos durante la hora de re-barrido; su coste crece con el log entero, no con el sujeto.
- *`uuid[]` y no `text[]`:* 16 bytes por entrada frente a 36, y el `CAST` del parámetro normaliza la caja sin
  `lower()`.

**Migración sin `CONCURRENTLY`.** Los índices se crean con `CREATE INDEX` normal dentro de la transacción de la
migración, lo que bloquea las escrituras de `event_store` mientras se construyen (a 1M de filas: 32 s el de `payload`, 5,5 s el de `metadata`);
sobre los despliegues de hoy, sin datos, es instantáneo. Con un log poblado, la receta es hacerlo **fuera de
banda y antes** de que corra la migración, en una sesión sin transacción abierta (`CONCURRENTLY` no puede ir dentro
de una): primero `CREATE OR REPLACE FUNCTION event_store_uuids(…)` con el cuerpo exacto de la migración, después
`CREATE INDEX CONCURRENTLY IF NOT EXISTS event_store_payload_uuids_idx ON event_store USING GIN
(event_store_uuids(payload))` y lo mismo para `event_store_metadata_uuids_idx` sobre `metadata`. Cuando la
migración corre después, su `CREATE OR REPLACE` reescribe la función con el mismo cuerpo y sus dos
`IF NOT EXISTS` no hacen nada, de modo que el pipeline `--all-or-nothing` no cambia. Si un build concurrente falla
deja el índice `INVALID` (`pg_index.indisvalid = false`), que no se usa pero se mantiene en cada escritura, y
`IF NOT EXISTS` lo daría por bueno: se borra con `DROP INDEX CONCURRENTLY` y se repite antes de migrar.

**Trigger de revisita:** (a) que un agregado-persona pase a ser **event-sourced de verdad** —una clave de stream
reescrita cambiaría la identidad de un agregado vivo—, o (b) que aterrice el **relay externo** de D8: un `UPDATE`
aguas arriba **no** se propaga a un sumidero ya replicado. Nótese que (b) no exime a la alternativa del
sustituto: el eje de `payload` se fuga igual, así que un relay necesita su propio dueño de borrado en ambos
mundos.

### D13 — La siembra de fixtures escribe el log, y lo hace **appendiendo, nunca publicando**

Las fixtures construyen los agregados por su **factoría de dominio** (`Bank::create(...)`), así que el agregado
*registra* el mismo `DomainEvent` que registraría uno creado por la aplicación. El loader lo persistía por ORM y
nadie hacía `pullDomainEvents()`, de modo que el evento se descartaba: 31 filas en `bank` y cero eventos en
`event_store`, con `bank_count` reportando `0` — correcto respecto al log y falso para quien lo lee. Y no era
reparable con `event:projection:rebuild`: un rebuild reproduce el log, y el log estaba vacío.

Tres piezas, y ninguna es prescindible:

1. `EventBackbonePurger` (decorador de `PurgerFactoryInterface`) extiende el purgado a `event_store`,
   `projection_checkpoint`, `handled_domain_event` y `messenger_messages`; los read models **no se enumeran**,
   se resetean por `Projector::reset()`, de modo que un proyector nuevo queda cubierto por estar registrado.
   El purgador de Hautelook es el del ORM y sólo trunca tablas de entidad; éstas son DBAL crudo. Sin esto cada
   recarga miente al alza: `eventId` se genera fresco por construcción, así que el `ON CONFLICT (event_id) DO
   NOTHING` de `DbalEventStore::append()` no puede absorber una resiembra y dos cargas dejan 62 creaciones
   sobre 31 filas. `messenger_messages` está por una razón distinta y menos evidente: un evento de banco aún
   encolado en el momento de la siembra se entrega después, `PersistDomainEventMiddleware` lo vuelve a
   appendear, y la fila de `event_store` que antes lo absorbía por `ON CONFLICT` acaba de ser truncada — así
   que inserta una creación fantasma para un banco que el purgado destruyó y el total supera al conteo de
   filas. `audit_log` queda fuera a propósito: `FixturesContext` lo limpia por sus propias razones y ampliar
   un purgado de dev al rastro de auditoría es una decisión aparte.
2. `RecordSeededDomainEventsProcessor` (`ProcessorInterface::postProcess`) appendea al `EventStore` lo que el
   agregado registró. **Appendea, no publica**, y ésa es la decisión: publicar por el `EventBus` convertiría la
   carga de fixtures en una operación con efectos — filas de outbox, entregas `async`, difusiones realtime y todo
   handler en proceso. Además cierra un riesgo en vez de esquivarlo: encolar un evento sobre una persona en un
   transporte persistente está prohibido aquí (D12; `api/.persistent-transport-policy`), y una siembra que publicase empezaría a encolar ids de
   persona el día que alguien enrutase uno, en silencio. Sin despacho, ninguna decisión de routing la alcanza. El
   `event_store` sí es terreno admisible para ese dato, porque tiene camino de borrado y las tablas de cola no
   — con la precisión que los registros ya hacen y que conviene no perder aquí: `DbalEventStoreSubjectAnonymiser`
   reescribe **identificadores** (por valor, sólo para un sujeto cuya identidad estuvo viva, y sin mitad
   detectiva detrás), no PII en general. La siembra pasa a escribir identificadores de las personas-fixture en
   `event_store` donde antes no escribía ninguno; el dato es sintético y sólo dev/test, pero la frase honesta
   no es «no hay PII nueva».
3. El replay explícito (`event:projection:rebuild --all` en `make db.load.fixtures`). El catch-up vivo lo dispara
   la **entrega** de un mensaje (`RunProjectionsOnDomainEvent` es un `#[AsMessageHandler]`), así que sin despacho
   no hay catch-up: sin esta línea el log queda sembrado y toda proyección conserva su valor previo. Gate:
   `SeededProjectionRebuildGateTest`, que también exige el orden — replicar antes de cargar reconstruye desde el
   log de la ejecución ANTERIOR, y el purgado de la carga trunca acto seguido el read model recién reconstruido,
   así que el total acaba en cero igualmente.

**Alcance: todo agregado, no sólo los proyectados.** Acotarlo a lo que algún proyector consume hoy
(derivándolo de `subscribedTo()`) reproduciría este mismo defecto para el siguiente proyector escrito, y dejaría
un log sembrado parcial que nada anuncia.

**Alternativa descartada:** sembrar `bank_count` a `COUNT(*)` tras las fixtures. Es barata y de radio cero, y
`event:projection:rebuild` —un comando soportado y documentado— la **deshace en silencio** volviendo a cero.
Una reparación que una operación de recuperación normal destruye legítimamente no es una reparación.

**Lo que esto no toca:** el escenario de selectividad de `count.feature` sigue insertando un banco por SQL crudo
y afirmando que el total no lo cuenta. Ese contrato es correcto y se conserva: la proyección cuenta eventos, no
filas. Lo que cambia es que una fixture deje de ser una fila sin historia.

**El sembrado garantiza presencia, no orden.** `occurred_on` se estampa al construir y `sequence` se asigna en
el orden en que el loader post-procesa los objetos, así que en una base sembrada las dos no son necesariamente
co-monótonas — en el camino vivo sí lo son, porque el append ocurre en el despacho. Hoy no afecta a nadie
(`BankCountProjector` es insensible al orden), y ordenar costaría un sort por un consumidor que no existe.

**Trigger de revisita:** (a) el primer proyector cuya corrección dependa del orden entre agregados, o (b) que
alguna lista de tablas del backbone vuelva a enumerarse a mano en dos sitios — hoy queda una,
`FixturesContext`, que mantiene su propio truncado post-carga y añade `audit_log`; nada compara las dos, y esa
divergencia es el mecanismo por el que este defecto regresa.

**Coste declarado:** la lane de aceptación no ejerce esta composición. `FixturesContext` trunca el backbone
*después* de cargar (por sus propias razones: la copia de respaldo por feature no debe arrastrar eventos entre
ejecuciones), así que en Behat los eventos sembrados se borran y los escenarios siguen fijando su propia línea
base. La composición extremo a extremo está **medida** (tres cargas seguidas: 31 filas, 31 eventos, total 31;
`GET /backoffice/banks/count` → `{"total":31}`), no gateada.

## Flujo completo

```
ESCRITURA (una transacción atómica)
  Aggregate.record(DomainEvent) → pullDomainEvents() → EventBus.publish(...$events)
     └─ TX:  bank row
             event_store      ← append  (Serializer: toPrimitives + metadata; aggregate_version=MAX+1)   [permanente]
             messenger_messages ← enqueue (transporte Doctrine)                                          [efímero]

ENTREGA VIVA (Messenger worker)                 LOG PERMANENTE (event_store, por `sequence`)
  REACTORES <Efecto>OnEvento (solo live)        ProjectionRunner.catchUp (checkpoint FOR UPDATE)
    email · Mercure · integraciones               └─ Deserializer(+Upcaster) → Projector.project → read model
    idempotencia por claim · NUNCA replay         REBUILD: reset + checkpoint=0 + catchUp
  RunProjectionsOnDomainEvent → dispara catchUp   relay futuro → BI / DW / CRM / API pública (por `sequence`)
```

## Alcance de la decisión original (todo, sin fases)

Backbone `Shared/Event/{Domain,Application,Infrastructure}` (contrato `DomainEvent` endurecido + mapper +
serializer/deserializer + upcaster + `EventStore` raw-DBAL + schema listener) · **historial de migraciones
aplastado a un único baseline** generado desde cero (`event_store` sustituye `domain_event`; `projection_checkpoint`;
`bank_count`; el resto del esquema intacto) — permitido por estar pre-prod · proyección `bank_count`
(proyector + runner + checkpoint + CLI rebuild + endpoint + listado PWA) · reactores Bank reubicados sin cambio
de comportamiento · gate `php.lint.event-bus` y `deptrac.yaml` actualizados al nuevo árbol · Behat de
observabilidad de eventos repuntado a `event_store`.

## Triggers de revisita

(a) Todos los eventos con organización → se evalúan `tenant_id` `NOT NULL` y partición por tenant. (b) Primer sink
externo (CRM/BI/DW/API pública) → relay aguas abajo del `event_store` por `sequence`. (c) Primer agregado
event-sourced o per-stream replay → se consume `aggregate_version`, que exige serializar antes el *append* (enmienda de D4). (d) Primera evolución de `eventVersion` →
primer `Upcaster` real. (e) Volumen → particionado por `recorded_on`. (f) Adopción de `CommandBus` (#263) → el
límite transaccional migra del `wrapInTransaction` al middleware (hereda el trigger del ADR anterior). (g)
Segundo adaptador productivo de `EventBus` con excepciones nativas distintas, **o** un caller que capture el
fallo de publicación → envolver en el borde con `Shared\Event\Domain\EventPublishingFailedException` (con
`$previous`) para estabilizar el contrato de fallo frente al cambio de adaptador y mapearlo en el pipeline RFC
9457 — hasta entonces, propagación cruda (D8). (h) Un read model de proyección crece de contador singleton a
multi-fila **consultable/ordenable/paginable/serializable** → se reevalúa entidad ORM de lectura (con metadata
pasiva) vs. repositorio de lectura dedicado, frente al raw-DBAL + schema-listener actual (D7). (i) First
consumer whose interest is *what changed* (selective notification, a field-level change log, a partial-resync
integration) → that **one** event gains a delta shape or a `changedFields` entry in its `payload`, never a global
field; until then, state snapshots (D10). (j) Event catalog scale/drift → the hand-maintained
`docs/architecture/event-catalog.md` is generated from the `RegisterDomainEventsPass` registry (plus a drift
gate) once the events outgrow a hand-kept list, or a first external integrator consumes the contract; until
then it stays hand-written, pointing at the pass as its source of truth. (k) El número de proyectores crece
(orientativo ≥ 5) **o** se observa contención sobre `projection_checkpoint` en el worker → pasar el `eventName`
entregado al runner y filtrar los proyectores por `subscribedTo()` antes de abrir la transacción de catch-up,
preservando la garantía exactly-once del checkpoint y añadiendo un catch-up completo periódico fuera del hot path
como vía de reconciliación (D11).
