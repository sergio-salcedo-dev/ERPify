# ADR — Auditoría operativa / de actor (`AuditLogger` → `audit_log`), eje separado del stream de dominio

> **Status:** accepted · **Date:** 2026-06-14 · **Last reviewed:** 2026-12-30 (D5.3 — how each filter is read; 2026-12-29: D5.3 — a row belongs to an organization or to nobody; 2026-12-25: D5.2 — the timeline is exported as CSV; D4 — the two erasure statements also clear `correlation_id`, and evidence rows are stored without one; 2026-12-24: D4 — a metadata key renamed; 2026-10-23: D4 — the closed, shaped and bounded
> vocabulary of `metadata`; 2026-10-22: D4 — the row's level as the provenance of `metadata.changes`; 2026-10-21: D4.2 — deferred re-sweep of the erasure passes; 2026-09-28: D3 reviewed — request-boundary
> `security` writes are refused inside an open transaction; D3.1 — `activity` writes synchronously)
> · **Scope:** cross-cutting `Shared` subsystem (capture + contract) + `Backoffice/Audit` module
> (read side). `BankAccountsViewed` is its first consumer; the **subsystem implementation** is
> its own epic and is not mixed with the code of the feature that surfaced it.
>
> Contexto temporal: la aplicación **no está en producción**; las tablas y políticas de retención
> de este ADR nacen sin compatibilidad hacia atrás.

## Contexto

Un ERP necesita responder preguntas que el stream de dominio **no** responde: *¿qué hizo un usuario
a lo largo de su jornada?*, *¿accedió o modificó algo que no debía?*, *reconstruir su sesión antes
de que algo se rompiera*. Esto es **observabilidad del actor**, no verdad de negocio.

ERPify ya tiene una auditoría, pero de **otro eje**: cada `DomainEvent` despachado se persiste en
`domain_event` como `StoredDomainEvent` (ver [`architecture-api.md`](../architecture-api.md) y la
tabla de [`bank-bankaccount-modeling.md`](./bank-bankaccount-modeling.md)). Eso audita *qué le pasó
al agregado* (estado), no *qué hizo la persona* (operación). Modelar `BankAccountsViewed` —una
lectura— hizo visible el hueco: una vista no es un cambio de estado de ningún agregado.

## Decisiones

### D1 — Eje separado: `AuditLogger` ≠ `DomainEvent`; **no** se renombra `StoredDomainEvent`

Se introduce un eje nuevo —auditoría operativa/de actor—, independiente del bus de dominio. La
superficie pública es **un único seam**, el puerto `AuditLogger->log(action, level, resource?,
metadata?)`; los módulos no conocen nada más. Tres ejes, sin solape:

| Pregunta                           | Mecanismo                    | Tabla                                |
|------------------------------------|------------------------------|--------------------------------------|
| ¿Qué le pasó al agregado? (estado) | `DomainEvent` → `EventBus`          | `domain_event` (`StoredDomainEvent`) |
| ¿Qué hizo el actor? (operación)    | `AuditLogger->log(...)`      | `audit_log` (`AuditLogEntry`)        |
| ¿Cómo funciona el sistema?         | logs / métricas              | —                                    |

**No existe un tipo público `AuditEvent`.** Detrás del seam viven dos piezas internas de
`Shared/Audit`, nunca expuestas a otros contextos:

- `RecordAuditEntry` — mensaje interno de Messenger (la vía async; ver D3). **No** es `DomainEvent`,
  **no** es evento de integración, **no** se publica fuera de `Shared/Audit`, **no** entra en el
  *event catalog* y **no** lo escucha ningún otro bounded context: existe solo como transporte
  interno hacia el worker de auditoría.
- `AuditLogEntry` — el modelo persistido append-only de la fila de `audit_log` (DBAL crudo, sin
  entidad ORM).

El nombre verbo-imperativo (`RecordAuditEntry`) y la ausencia de un tipo `AuditEvent` hacen las dos
fugas semánticas habituales —"parece evento → al event catalog", "va por un bus → lo escucho en otro
contexto"— estructuralmente imposibles, no solo prohibidas por convención.

`StoredDomainEvent` es la **foto en reposo de un `DomainEvent`**, no un "evento de auditoría
genérico": el nombre es correcto y se mantiene.

Descartado: que el mensaje de auditoría (`RecordAuditEntry`) extienda `DomainEvent` — lo despacharía al `EventBus`
y lo persistiría en `domain_event` vía `PersistDomainEventMiddleware`, contaminando outbox/replay y
lo que consumen otros contextos con telemetría de lectura; además `aggregateId` no aplica a una
vista de lista. Descartado: un tipo público `AuditEvent` o un sufijo `...Command`/`...Event` para el
mensaje interno — arrastra semántica de event bus / CommandBus aunque no se use y reintroduce justo
la fuga que este eje evita. Descartado: renombrar `StoredDomainEvent → AuditLogEntry` — pierde
precisión **y** colisiona con el concepto nuevo.

### D2 — Captura híbrida; la **política decide antes de persistir**, no el hook

Dos puntos de captura, una sola decisión de "qué se guarda":

- **Access-log genérico**: un `EventSubscriber` sobre **`kernel.terminate`** (se ejecuta *tras*
  enviar la respuesta → coste de latencia nulo), acotado a `/api/*`.
- **Acciones de fuerte semántica**: llamadas explícitas `AuditLogger->log(...)` en Application para
  exportaciones, vistas de datos sensibles, denegaciones de permiso, etc. (contexto que el hook no
  conoce).

El kernel **solo captura contexto**; un `AuditPolicy` decide si la interacción es auditable y a qué
nivel **antes** de invocar `AuditLogger->log(...)`. Las denegaciones de permiso se enganchan al pipeline
RFC 9457 existente (un listener sobre `AccessDeniedException`, ver
[`api-error-contract.md`](../api-error-contract.md)), no esparcidas por los handlers.

Descartado: *coarse-grained* (solo endpoints sensibles) → pierde acciones de UI relevantes para la
reconstrucción de jornada. Descartado: *fine-grained* (cada request) → "log explosion" (assets,
proxy al PWA, Mercure, healthchecks). Descartado: capturar todo y **decidir en la persistencia** →
IO desperdiciado y decisión tardía.

### D3 — Persistencia por nivel: `activity` async, `security` write-before-send; transporte `audit` dedicado

> **Enmendada por [D3.1](#d31--enmienda-activity-pasa-a-escritura-síncrona-retira-la-cola-cierra-376).** El mecanismo de
> entrega de `activity` pasó a **escritura síncrona**; el transporte `audit`, `RecordAuditEntry` y su handler dejaron de
> existir. El **contrato de durabilidad por nivel** (`activity` best-effort · `security` propaga el fallo) que fija esta
> decisión **se conserva íntegro** — es ortogonal al mecanismo. El texto siguiente queda como registro histórico.

`AuditLogger->log(...)` **ramifica por `level`**, porque los dos niveles tienen contratos de
durabilidad distintos:

- **`activity`** (alto volumen, observabilidad) — `AuditLogger` despacha un `RecordAuditEntry` al
  transporte Messenger dedicado `audit` y un `RecordAuditEntryHandler` lo inserta en `audit_log`.
  Modelo **best-effort**: el *request path* queda libre de IO de auditoría y **acepta** perder un
  registro si el proceso muere antes de encolar.
- **`security`** (denegaciones, elevaciones, uso de API keys — raro y fuera del path caliente) —
  inserción **síncrona write-before-send** en el mismo ciclo de request: una denegación nunca se
  pierde en silencio si la request llegó a ejecutarse. Reutiliza el escritor DBAL idempotente
  (`INSERT … ON CONFLICT (id) DO NOTHING`), de modo que un eventual reintento async de respaldo es
  un no-op por PK. Si esa inserción síncrona falla, la **excepción se propaga** (la request denegada
  no se completa en silencio): la frontera best-effort (swallow + warning) aplica **solo** a
  `activity`, nunca a `security`.

**Transporte `audit` dedicado** (no comparte el `async` de los `DomainEvent`): son dos modelos de
cola distintos —el de dominio es *consistency-sensitive* (write-before-send/outbox), el de auditoría
es *loss-tolerant* y de mayor volumen—. Aislarlos fija tres invariantes operativas: auditoría no
puede bloquear la propagación de `DomainEvent` (head-of-line coupling), no puede saturar el
transporte `failed` de dominio, y su escalado no afecta a los consumidores de `event_store`. En dev
se pliega en `messenger_worker`; en prod puede tener su propio worker (mismo patrón que
`scheduler_maintenance` / `scheduler_worker`).

**Durabilidad de `security` frente a la transacción del llamador (invariante a cablear en Epic 2).**
El escritor DBAL no abre transacción propia: usa la `Connection` por defecto, así que un `INSERT`
`security` síncrono se enrola en la transacción que el request tenga abierta. En Epic 1 no existe
productor `security` y el único camino vivo (`activity`) escribe en el worker, fuera de toda
transacción de negocio, por lo que la garantía no está en riesgo todavía. Pero cuando Epic 2 capture
`AccessDeniedException`, la denegación puede ocurrir dentro de un request con una transacción de
negocio que luego haga rollback, que se llevaría consigo la fila `security` —rompiendo "una
denegación nunca se pierde"—. Invariante de diseño que el productor `security` de Epic 2 **debe**
satisfacer: o no hay transacción de negocio abierta al registrar la denegación, o la escritura
`security` persiste **fuera** de la transacción ambiente y commitea aparte (p. ej. una segunda
conexión DBAL o semántica `REQUIRES_NEW`). El mecanismo concreto se decide en Epic 2; aquí se fija
que «escribir-antes-de-responder» sólo es durable si la escritura no comparte la transacción de
negocio que puede revertirse.

**Revisión (2026-09-28): el invariante se hace cumplir, no se afirma.** Aplica sólo a las filas
`security` que registran un rehúso **en la frontera de la request** —`ACCESS_DENIED`,
`INVALID_CURRENT_PASSWORD`, `AUDIT_TRAIL_READ`, `SELF_TARGETED_ACT_REFUSED`,
`USER_AVATAR_WRITE_REFUSED`—. Los productores
`security` de caso de uso (`ChangeUserRoles`, `JoinOrganization`, `UnlockUserAccount`,
`FulfilIdentityErasure`…) escriben **dentro** de su transacción a propósito: su fila debe revertirse con
el cambio que describe, y siguen llamando a `AuditLogger` directamente. Los listeners de frontera pasan
por un seam único, `Shared\Audit\Infrastructure\Http\RequestBoundarySecurityAudit`, que antes de escribir pregunta
`isTransactionActive()` a la **misma** `Connection` por defecto que usa `DbalAuditLogWriter`: sin
transacción, escribe en autocommit y la fila está commiteada cuando el listener vuelve (antes de que el
responder fije la respuesta); con una abierta —que sólo puede ser una fuga, porque `wrapInTransaction`
revierte antes de relanzar— **rehúsa** con `LogicException` sin escribir. Ese rehúso, y un fallo de
persistencia, **no se lanzan desde un listener de `kernel.exception`**: `HttpKernel::handleThrowable()` no
envuelve a sus listeners en ningún `try`, así que un throwable que saliera de ahí escaparía del kernel sin
Problem Details. Los listeners de `kernel.exception` se lo entregan al evento a través de
`RequestBoundarySecurityAudit::recordOnException()` (`setThrowable()`) y el responder contesta el 5xx como
RFC 9457 y lo registra; el de `kernel.response` sí lanza, porque desde ahí el kernel lo reconduce por su
propio manejo de excepciones. Lo entregado sigue nombrando lo que se registraba: el rehúso encadena la
excepción de la request como `previous`, y un fallo de persistencia se envuelve en una `RuntimeException`
que nombra la acción y la clase de lo rehusado, con el fallo como `previous` —el único hueco de la cadena
va a la causa sobre la que hay que actuar—. **Y el propio seam lo reporta a Sentry**, porque nadie más lo
hará: el `ErrorListener` de Sentry corre a prioridad 128, antes que estos listeners (32), así que sólo vio
el throwable original —un `ClientError` que `before_send` descarta— y nunca el 5xx que lo sustituyó, y la
línea de log del responder no lleva throwable. Sin ese reporte, una fuga de transacción —justo lo que el
rehúso existe para hacer visible— contestaría un 500 que ninguna alerta ve. Se descartan el handler
Monolog→Sentry (ya rechazado en `sentry.yaml`: duplica cada 5xx que el listener sí captura) y reenviar el
evento (un segundo despacho de `kernel.exception` re-ejecutaría todos sus listeners). El `HubInterface` es
opcional porque el bundle no se carga en test; sin él el fallo se entrega igual, sin reportar.
Se elige la lectura «probar que se escribe fuera de toda transacción» y se descarta la de «commitear
aparte» (segunda conexión DBAL o `REQUIRES_NEW`): una segunda conexión duplica el pool y el sellado para
un caso que no debería ocurrir, y ocultaría la fuga en vez de hacerla visible; hacer rollback de la
transacción ajena destruiría trabajo que no es del listener. D3 prefiere un 5xx a una pérdida silenciosa,
y eso es lo que produce el rehúso. Lo prueban `RequestBoundarySecurityAuditTest` (unitario) y
`RequestBoundarySecurityAuditFunctionalTest` (contra Postgres, visibilidad desde una segunda conexión), y
`BoundarySecurityAuditSeamGateTest` impide que un fichero de `Infrastructure/Http/` distinto del seam
escriba `AuditLevel::SECURITY` por su cuenta, y que un listener de
`kernel.exception` llame a `record()` en lugar de `recordOnException()`.

**Coste en el worker, medido en el código y no supuesto.** DoctrineBundle sólo reinicia entre peticiones el
registro `doctrine` (los entity managers) y su recolector de depuración, **no la conexión**: en el worker
de FrankenPHP una transacción filtrada sobrevive a la petición que la abrió, y desde entonces cada frontera
auditada de **ese** worker responde 5xx hasta que se recicla. Es el precio consciente de hacer visible la
fuga en lugar de absorberla; revertirla al final de cada petición contendría el radio a una sola, pero
cambia lo que prueban los tests funcionales que abren una transacción y después hacen peticiones, y queda
como decisión abierta.

**Quién queda fuera del seam, y por qué.** Los productores `security` de caso de uso escriben dentro de su
transacción (arriba). Los `Record*AuditBestEffort` (`RecordLockoutAuditBestEffort`,
`RecordRecoveryThrottleAuditBestEffort`, `RecordLockoutNoticeAuditBestEffort`,
`RecordRecoverySecretAuditBestEffort`) escriben **después** del
commit de su caso de uso y tragan el fallo por decisión —su fila proyecta un hecho que ya persiste el
`event_store`—, así que no son frontera HTTP ni se enrutan por aquí. Los cuatro escriben en una transacción
propia bajo el bloqueo de la fila `identity_user` del sujeto (`IdentityRowLock`: un `SELECT … FOR KEY SHARE` sobre
la conexión —el modo más débil que aún espera al `FOR UPDATE` y al `DELETE` de la erasure, sin hacer esperar a
otro escritor tardío ni a un `UPDATE` que no toca la clave—, sin hidratar `User` ni vaciar el entity manager, con la espera acotada por `lock_timeout`), en el
orden de la erasure (`identity_user` → `audit_log`), así que no pueden confirmar una fila que lo nombre tras la
pasada de la erasure: o confirman antes y la pasada la redacta, o esperan y no encuentran sujeto. Una espera que
agota su cota es una proyección omitida y reportada, no una fila escrita; lo que escape a todo ello lo señala
`identity:gdpr:reconcile-subject-references`. Los comandos de operador
(`EraseActorAuditTrailCommand`, `InspectStoredIdentityIntegrityCommand`) escriben en su propio proceso y
no pierden el fallo en silencio: lo cuentan por la salida de error al operador, y `audit:gdpr:erase` lo
ya no necesita un código de salida propio para "borrado pero sin registrar": la reescritura y su `GDPR_ERASURE_EXECUTED` se confirman en una sola transacción (`EraseActorAuditTrail`), de modo que un fallo del autoaudit revierte el borrado y la ejecución se puede repetir.

El sistema es, por diseño, **observabilidad operativa con pérdida parcial tolerada en `activity`**,
**no** logging forense uniforme: `security` es traza *compliance-grade* (durable), `activity` es
telemetría de jornada (best-effort).

Descartado: best-effort **uniforme** para ambos niveles — abre un *gap* silencioso justo en el nivel
`security`, que es el que existe para la investigación forense y el cumplimiento (D4/D6). Descartado:
`INSERT` síncrono **para todo** → latencia p95 y contención de DB en el alto volumen de `activity`.
Descartado: compartir el transporte `async` con los `DomainEvent` → mezcla semánticas de
retry/DLQ/throughput y reintroduce el acoplamiento de fallos que D1 evita en el tipo.

### D3.1 — Enmienda: `activity` pasa a escritura síncrona (retira la cola, cierra #376)

**Enmienda a D3 (issue #376).** `activity` deja de encolarse: se escribe **síncronamente** vía `AuditLogWriter`, igual
que `security` y `change`. Se eliminan `RecordAuditEntry`, `RecordAuditEntryHandler` y el transporte `audit`. **D4 y
D4.1 no cambian.**

**Qué disparó la revisita.** #376: una entrada `activity` **encolada antes** de un borrado GDPR y **consumida después**
re-insertaba el `actor_id`/`ip`/`user_agent` originales con `actor_erased = FALSE` — resucitando la PII que el `UPDATE`
de anonimización (D4) acababa de borrar. `ON CONFLICT (id) DO NOTHING` no protege: la fila tardía tiene id propio. El
trigger de revisita que U-5b dispara (exponer el erase a admins en consola) eleva la frecuencia del disparo.

**Por qué se retira la cola en vez de compensarla.** Se descartó un *tombstone* de `actor_id`s: un mapa
`(actor_id → pseudónimo)` es **exactamente la tabla de mapeo que D4 prohíbe por escrito**, y una huella del `actor_id`
no es de un solo sentido porque el espacio de ids es **enumerable** (con la tabla `users` se recupera el mapa) — sería
un oráculo de re-identificación, estrictamente más débil que el HMAC→UUID que D4 ya descartó. Drenar antes de borrar es
**incorrecto**: no se puede drenar lo que el transporte `failed` reinyecta semanas después.

**La justificación de D3 no se sostiene.** D3 justificaba la cola con «libera el request path de IO de auditoría» y
«latencia p95». Pero el transporte es `doctrine://default` —la cola `audit` es una tabla Postgres en la **misma base y
conexión** que `audit_log`—, y la captura genérica de `activity` corre en `kernel.terminate`, **después** de enviar la respuesta (un
módulo que nombra su propia acción escribe en plena petición).
Medido (microbenchmark de una conexión + pgbench bajo carga concurrente, tablas scratch de DDL idéntico): el `INSERT`
directo no añade latencia visible al cliente (post-terminate), y bajo carga los dos caminos son **indistinguibles** en
throughput/latencia (el coste de commit/fsync domina y es idéntico). La vía async hacía **~3,2x el trabajo total de BD**
por entrada. Así que la cola no compraba lo que D3 le atribuía.

**Bonus estructural.** La cola era una **segunda copia durable de PII** (`messenger_messages`, y su sumidero permanente
en el transporte `failed`) que ninguna política de este ADR —retención, borrado, redacción— gobernaba. Retirarla la
elimina.

**Ventana residual (aceptada).** Una petición que **empieza antes** del `UPDATE` de anonimización y cuya escritura en
`terminate` **commitea después** aún registra el `actor_id` original. Es la **misma carrera de duración-de-request** que
`security` (write-before-send) y `change` (`onFlush`) ya tienen, y que este ADR tolera desde el día uno — no una laguna
nueva. La cola convertía esa ventana de milisegundos en una **ilimitada** (reintentos, `failed`, replay diferido); la
enmienda la devuelve a su duración natural.

**Contrato preservado.** El SLA por nivel de D3 es ortogonal al mecanismo y **no cambia**: `activity` sigue siendo
best-effort (fallo tragado + una línea de log sin contexto tainted), `security` sigue propagando el fallo. La rama
`change` (síncrona en la transacción de flush) es intacta.

**Riesgo aceptado (best-effort, explícito).** Con la cola, un hipo transitorio de BD dejaba la entrada `activity` en el
transporte `failed` para reintentar; ahora ese mismo hipo **la pierde** (se traga y se reporta). Es la contrapartida
consciente de retirar la cola, y cae dentro del best-effort que D3 ya declara. **No se añade reintento síncrono:** para
este write —`INSERT` autocommit de una fila con `id` v7 acuñado por el cliente, esquema con solo PK (sin FK ni otro
UNIQUE)— las clases reintentables (deadlock/serialization) no contienden, y la que sí ocurre (conexión perdida) no se
recupera sobre la misma `Connection` (DBAL 4 no reconecta) sin arrastrar gestión de ciclo de vida de conexión al camino
best-effort. La pérdida se cubre por **observabilidad**, no por durabilidad: best-effort significa pérdida
**visible**, no pérdida evitada — y visible exige un **canal** que producción entregue, no un nivel. El reporte
sale por `observability`, un stream always-on que `monolog.yaml` excluye por nombre del `main`
`fingers_crossed`; el nivel es `error` por lo que la línea afirma, no por si sobrevive. Esa distinción es la
corrección que costó una medición: subir el nivel en el canal por defecto sí habría hecho llegar la línea, pero
**activando** el buffer, que vuelca todo lo que la petición acumuló —incluida la dirección del usuario que
`ContextListener` registra a `debug`—. Medido: con el canal por defecto el fichero no crece **ni un byte** tras
un `write()` que sí lanzó; con `observability`, llega sin abrir buffer. Visible **no** es alertable: el puente
Monolog→Sentry sigue desconectado a propósito y la línea llega a stderr y a nada más. El vector dominante de pérdida sigue siendo que `kernel.terminate` no
dispare (SIGTERM/reciclado del worker), que ningún reintento de BD toca.

**Alcance de esa decisión: el `INSERT` de `activity`, no toda contención de la aplicación.** El argumento mide un
write concreto —una fila, autocommit, esquema con solo PK— y para ése se sostiene. No cubre la transacción del
borrado GDPR, que tiene otra forma: `FulfilIdentityErasure` corre el pase de actor, el pase de recurso y el
anonimizador del `event_store` bajo una sola transacción, y el último reescribe y bloquea filas de la tabla en la
que el outbox está insertando en paralelo. Desde la enmienda de 2026-10-23 a D12 de
[`event-store-and-projections.md`](./event-store-and-projections.md) las encuentra con un índice y no con un scan
secuencial, lo que acorta la transacción pero no elimina esa concurrencia: el `UPDATE` sigue tomando locks de fila
mientras dura el borrado. Ahí las clases reintentables sí son plausibles.
**Lo que se añade no es reintento** —la decisión de arriba sigue intacta— **sino traducción**:
`DoctrineTransactionManager` convierte cualquier `RetryableException` de DBAL en `TransientTransactionFailure`, o
sea 503 `transient-transaction-failure`, de modo que un `40P01` deja de salir como 500 `unhandled-exception`. El
llamador recibe «reinténtalo» en vez de «el servidor está roto»; reintentar sigue siendo cosa suya.

**Trigger de revisita.** Si `MESSENGER_TRANSPORT_DSN` migra a un **broker real** (AMQP/Redis/SQS), el `dispatch` pasa a
ser más barato que un write a BD y la absorción de picos deja de ser gratis — reconsiderar entonces una cola de
`activity` (y, con ella, la pregunta del tombstone). Hoy, con transporte Doctrine, la cola era coste neto.

Descartado: *tombstone* consultado en la escritura (reintroduce la tabla de mapeo que D4 rompe). Descartado: barrido
periódico que re-anonimiza (convierte un invariante en convergencia eventual gobernada por la frecuencia de un cron)
— para la cola que aquí se retira; D4.2 lo adopta para lo que una petición en vuelo confirma tras el borrado, donde
no había invariante que perder.
Descartado: documentar la ventana async como riesgo residual (no sustituye a cerrarla).

### D4 — Niveles, retención diferenciada, append-only y GDPR

**Tres niveles** (`activity`, `security`, `change`). El nivel no es sólo una ventana de
retención: **fija también cómo se escribe la fila** —`activity` en diferido, `security` síncrono antes de la
respuesta, `change` dentro de la transacción que describe—, de modo que una propuesta de cuarto nivel tiene
que aportar un modo de escritura nuevo, no sólo una retención distinta. `audit_log` es **append-only**: la
ruta caliente sólo inserta.

`audit_log` **es PII** (`actor_id`, `ip`, `user_agent`). Las mutaciones no-append **no** son scripts
operativos sueltos: el log admite un **conjunto cerrado de tres políticas de mutación de primera clase**
—la poda, el borrado GDPR del eje **actor** y el del eje **recurso**—, cada una con semántica definida y
disparador propio; cualquier otra escritura es append (cerrado por gate: ver «Cerrado» más abajo).

**La poda exime la evidencia del propio borrado, y eso no la convierte en una cuarta política.** Sigue
siendo un solo `DELETE` con un disparador; lo que cambia es su predicado, que ahora excluye
`AuditErasureEvidence::ACTIONS`, y una segunda sentencia del mismo disparador, umbral y advisory lock que
acota lo que esas filas conservan (abajo). El principio es **la evidencia no puede caducar antes que aquello que
atestigua**: la lápida de `dek_keystore` que responde por un `GDPR_SUBJECT_ERASED` se conserva para siempre
a propósito y el reconciliador las anti-junta sin cota temporal, así que dejar caducar la evidencia vuelve
ese par **insatisfacible** — cada sujeto crypto-shredded pasa a reportarse como divergencia, a diario y para
siempre. La exención llavea por `action` y **nunca** por `level`, porque `action` es lo que lee el control
detectivo: discriminar por columnas distintas es exactamente cómo los dos controles derivarían en silencio.
Va como dato en `AuditRetentionThreshold` —no como literal dentro del SQL del adaptador— y viaja en **todas**
las líneas del plan, no sólo en la de `security`, para que mover la evidencia de nivel no reabra el agujero.

Centralizar los literales en `AuditErasureEvidence` impide que un token **derive**: renombrarlo rompe la
compilación en vez de devolver la fila a la barrida en silencio. No dice nada del otro sentido —un miembro
**ausente**, un tercer contexto que acuña su propia acción de evidencia sin apuntar a esa clase—, y esa
omisión falla hacia el borrado. Por eso el conjunto cerrado tiene registro: `api/.audit-evidence-actions`
clasifica cada acción que `src` declara como constante en un colaborador de `AuditLogger`, y
`make php.lint.audit-evidence` comprueba completitud, obsolescencia y acuerdo en **ambos** sentidos con
`AuditErasureEvidence::ACTIONS`. Lo que un verde no prueba está en la cabecera del registro —sobre todo que
nunca juzga la clasificación: un `ordinary` sobre evidencia real pasa.

**Qué conserva la exención, y qué no.** Estas filas se acuñan por `SealedAuditEntryFactory`, que sella
metadata de petición en **toda** entrada; un borrado ejecutado por HTTP escribe por tanto el `ip` y el
`user_agent` del administrador actuante junto a su `actor_id`. La fila y su `actor_id` se conservan para
siempre: la atribución es para lo que existe la evidencia. `ip` y `user_agent` no. `DbalAuditLogPruner`,
tras el `DELETE` de cada nivel y bajo el mismo advisory lock, los pone a `NULL` en las filas exentas que ya
pasaron el umbral **de su propio nivel** —el mismo `AuditRetentionThreshold` que aplica el `DELETE`, hoy
365 días en `security`—, nunca un literal:
`UPDATE audit_log SET ip = NULL, user_agent = NULL WHERE id IN (SELECT id … AND action IN (:exempt) AND
actor_erased = FALSE AND NOT (actor_type = 'anonymous' AND resource_erased) AND (ip IS NOT NULL OR user_agent IS
NOT NULL) ORDER BY id FOR UPDATE)`.
- `NULL` y no `[REDACTED]`: el centinela significa «lo anonimizó un eje de borrado», y la retención no lo es.
- Nunca reescribe una fila que otra política ya resolvió, y dos escriben el centinela: `actor_erased = FALSE`
  la aparta de las que redactó el pase de actor, y `NOT (actor_type = 'anonymous' AND resource_erased)` de las
  que redactó el de recurso, las únicas en que ese pase lo escribe. No `resource_erased = FALSE` a secas: un
  `GDPR_SUBJECT_ERASED` nombra a su sujeto como recurso, así que ese pase le sube la marca dejando intacta la
  dirección real del administrador, y esta sentencia tiene que alcanzarla.
- Adquiere en `id` ascendente —el orden que el `DELETE` y el pase de actor se imponen a sí mismos y que
  `DbalAuditSubjectRowLock` impone al de recurso en los caminos que lo toman— y no escribe `level`,
  `occurred_on` ni `action`, así que no acorta un lote del `DELETE`. Sin `LIMIT`: tras el `DELETE` de su nivel
  sólo las filas exentas quedan más allá del umbral. Medido en PostgreSQL 19 sobre población sembrada y
  `ANALYZE`ada: scan de `audit_log_organization_action_idx`, un descenso por organización, y sort por `id`, nunca un
  seq scan; por eso no hay índice parcial atado a `ACTIONS`, que exigiría una migración cada vez que el conjunto cambie.
- Los niveles corren en el orden de `AuditLevel::cases()`: un nivel cuya sentencia falle una y otra vez detiene
  el `DELETE` y el vaciado de todos los posteriores hasta que se arregle (la forma ya existía para el `DELETE`).
Dentro de la ventana la única vía de eliminación sigue siendo el pase de actor, que casa por `actor_id`: la
ruta de *identidad* se **rechaza** mientras el sujeto conserve `ADMIN` (409
`administrator-erasure-requires-demotion`), y el comando `audit:gdpr:erase` no lleva esa puerta. Los caminos
por CLI escriben ambas columnas nulas en las filas que acuñan, porque corren fuera de petición como `system`.

Descartado: conservar las tres columnas para siempre, que fue la aceptación anterior (#718) — la exención
volvía inmortal justo el trío cuya ventana acotada *es* la minimización, y su revisita dependía de un recuento
en producción que nadie observaba. Descartado: no sellar metadata de petición al escribir estas filas — le
quitaría atribución a la única clase de fila cuyo propósito **es** la atribución mientras la ventana aún la
cubre. Descartado: un umbral propio para las exentas — dos reglas donde una basta mientras nadie exija otra.

**Sopesado y aceptado: el `actor_id`.** Las dos acciones de evidencia no tienen la misma retención correcta,
sólo el mismo suelo de «más que el techo de `security`». `SUBJECT_ERASED` necesita *nunca*, porque su falsador
es eterno. `ACTOR_TRAIL_ERASED` responde por marcas `actor_erased` en filas `change`, que se podan a los cinco
años: retener su `actor_id` para siempre **sobre-retiene al administrador actuante** más allá del punto en que
algo pueda contrastarlo. Aun así quedan exentas las dos: un suelo acotado para `ACTOR_TRAIL_ERASED` parte una
regla en dos por una diferencia que ningún lector inferiría de las filas.

**Lo reabre:** que el asesor exija conservar la IP de estas filas durante el plazo de prescripción — entonces
un umbral propio para las exentas, no el del nivel.

**«Cerrado» significa cerrado por gate.** `SanctionedLogMutationGateTest` declara las tres políticas —la poda con sus dos
sentencias— junto con el único `UPDATE` de `event_store` y exige **igualdad** entre ese conjunto y lo que `api/src` emite sobre las dos
tablas: una cuarta política pone el build en rojo, y también la desaparición de una de las tres. Lo que un verde
**no** prueba está en la cabecera de ese gate; la decisión, en D12 de
[`event-store-and-projections.md`](./event-store-and-projections.md).

- **Política de retención (la poda) — la *única* `DELETE`**, seguida en cada nivel del `UPDATE` que vacía
  `ip`/`user_agent` de las filas exentas pasado su umbral (arriba). Retención **por nivel** (`security` >
  `activity`), expresada como dato por una `AuditRetentionPolicy` de dominio (`thresholdsAt(now)` → un
  plan de cutoffs por nivel) y ejecutada por un pruner idempotente que **borra en lotes** (acota duración
  de lock y presión de vacuum; la exposición real es el barrido inicial/backfill, no el ~día de
  steady-state) bajo un **advisory lock** de Postgres reutilizable (un único barrido a la vez —
  defense-in-depth ante un scheduler escalado por error, no requisito de corrección: el `DELETE` por
  condición temporal es idempotente y prod corre un `scheduler_worker` de réplica única). Reutiliza el
  patrón `HandledDomainEventPruner` (ver [`domain-event-handler-idempotency.md`](./domain-event-handler-idempotency.md))
  y es el **primer caso conforme** al [`maintenance-job-execution-contract.md`](./maintenance-job-execution-contract.md).
- **Política de cumplimiento GDPR (el erasure) — `UPDATE`, nunca `DELETE`.** El "olvídame"
  **anonimiza de forma irreversible la identidad del actor conservando la traza de seguridad**. Un único
  `UPDATE` reescribe `actor_id` en todas las filas del sujeto con **un UUID aleatorio nuevo acuñado en el
  borrado** —sin valor original, sin tabla de mapeo, sin derivación determinista— y redige
  `ip`/`user_agent` al centinela `[REDACTED]` —literal **reservado** a las dos sentencias de supresión:
  el constructor de `AuditProvenance`, por el que pasa toda entrada de `AuditLogEntry::create()`, reescribe un
  valor capturado que lo iguale (sin espacios en los extremos, sin distinguir mayúsculas) como
  `[client-supplied] <valor>`, así que una cabecera `User-Agent: [REDACTED]` no fabrica evidencia de una
  redacción en las filas capturadas desde que esa regla se desplegó (las anteriores no se reescribieron y
  pueden conservar un literal enviado por el cliente; los flags lo atribuyen igual, ver más abajo; y el
  prefijo también es forjable: sólo garantiza que el valor difiere del centinela)—. No borra filas; la traza
  (`action`, `level`, `occurred_on`,
  recurso) sobrevive y queda **enlazada intra-sujeto** porque las N filas comparten el
  nuevo id; el `correlation_id` no sobrevive (más abajo, *El borrado vacía `correlation_id`*). No queda nada que invierta el reemplazo (ni clave ni tabla de mapeo), pero no es una
  anonimización efectiva (Recital 26): las N filas comparten un seudónimo estable, y mientras otros registros
  puedan emparejarse con una de ellas por hora y ruta, el rastro puede volver a llevar a la persona. Lo que
  queda abierto está en [`PRODUCTION_SECURITY_CHECKLIST.md`](../../PRODUCTION_SECURITY_CHECKLIST.md) §7.
  `ip`/`user_agent` se **almacenan completos** y solo se redactan en la supresión (minimización en el
  **disparador GDPR**, no en origen), preservando el valor forense hasta entonces. Lo dispara un comando
  de consola (`audit:gdpr:erase <actor-id>`; operador-driven mientras no haya auth que proteja un
  endpoint) y se **auto-audita** como entrada `security` `GDPR_ERASURE_EXECUTED` con el pseudónimo
  resultante —nunca el id original—, de modo que el cumplimiento es demostrable sin re-identificar.
  Coherente con "hard delete por defecto, salvo que el borrado rompa un requisito" de
  [`rules/database.md`](../rules/database.md); se registra en [`rules/security.md`](../rules/security.md)
  y `PRODUCTION_SECURITY_CHECKLIST.md`.
  **Atomicidad borrado ↔ auto-auditoría (cerrada 2026-11-25).** El `UPDATE` de anonimización y la entrada
  `security` `GDPR_ERASURE_EXECUTED` se confirman en una sola transacción (`EraseActorAuditTrail`, por el puerto
  `TransactionManager`, nunca una transacción DBAL cruda anidada): si el autoaudit falla, el borrado se revierte,
  el id original sigue coincidiendo y la ejecución se puede repetir. Antes, una caída entre ambos pasos dejaba el
  borrado hecho sin su evidencia y un reintento informaba falsamente «nada que borrar». El comando CLI es un
  adaptador fino: conserva la confirmación, el `--dry-run` y los códigos de salida, y el código 3
  (`ERASED_UNRECORDED`) desaparece porque su estado ya no es alcanzable. **Residuo:** una conexión perdida en el
  propio `COMMIT` deja un resultado que el llamador no puede conocer; el mensaje remite a `--dry-run` (cero filas
  para el id original significa que se confirmó). **Un segundo *statement* en `anonymise`** (#555) queda ahora
  dentro de la misma frontera, de modo que el borrado a medias — actor anonimizado y recurso no — sigue sin ser un
  estado observable. *Nota sobre la regla de no anidar:* DBAL 4.4.4 usa savepoints en toda transacción anidada y
  `setNestTransactionsWithSavepoints(false)` lanza; la regla se mantiene por su otra razón, que sigue en pie: una
  sola frontera de transacción es lo que impide el borrado a medias.
- **El borrado vacía `correlation_id` (decisión del propietario, 2026-12-24).** El id de correlación nombra un
  acto, no a una persona, pero el mismo valor descansa en sitios que ningún borrado alcanza —cada registro de
  log, Sentry y el log de acceso de Caddy, que guarda la **ruta** de la petición junto al id—, así que una fila
  que lo conserve une su seudónimo con la línea que nombra a la persona. Los dos `UPDATE` de supresión (actor y
  recurso) escriben `correlation_id = NULL` **en la misma sentencia**: el conjunto cerrado no crece, el contrato
  de bloqueo (`ORDER BY id … FOR UPDATE`) no cambia, y el re-barrido de D4.2 lo hereda. Por eso la columna es
  *nullable*; `NULL` sólo significa «anonimizada» o «evidencia de un borrado», nunca «olvidada», porque
  `SealedAuditEntryFactory` sella siempre el id del contexto y sólo `AuditProvenance::uncorrelated()` lo quita.
  Lo que sigue concreta esa decisión: (decision by director under the owner's delegation), 2026-12-24 y 2026-12-25.
  **Las filas de evidencia se escriben ya sin él** (`AuditErasureEvidence::covers()` en `AuditLogEntry::create()`).
  No es simetría: la petición que borra es `POST /users/<id real>/erase`, su línea de acceso lleva esa ruta y el
  id de la petición, y la fila de evidencia guarda el **seudónimo**. Correlacionada sería la tabla de mapeo que
  esta política prohíbe, partida en dos ficheros. Se aplica a las dos acciones, también al borrado de una cuenta
  bancaria, cuya evidencia nombra igualmente su ámbito: una regla por acción, no por tipo de recurso.
  **Un evento que no nombra a la persona, pero cuya petición sí la lleva en la ruta, se guarda sin él.** Ningún
  borrado podría encontrarlo después, porque el pase de `event_store` casa por el id de la persona. Lo declara el
  propio evento (`StoredUncorrelated`) y lo cumple el serializador; el sello del sobre en cola no cambia. Repasadas
  las rutas con un id de persona en el manifiesto (`/backoffice/users/{id}…`) contra lo que publican sus casos de uso:
  roles, estado, desbloqueo, segundo factor e invitaciones emiten sólo eventos cuyo agregado o `payload` es la
  persona, que el borrado ya reescribe; el único que no la nombra es `ImageDeletionRequested`, publicado al
  reemplazar, quitar o borrar un avatar y por las tareas de derivados que esas peticiones encolan.
  **Las filas hermanas conservan el suyo.** Una fila que comparte el id con una vaciada y no nombra a la persona
  ni como actor ni como recurso (la de otro actor o la de `system` en una entrega que aquella petición causó) no
  lleva el seudónimo. Medido sobre seis **actos de la propia persona** (alta, edición y baja de un banco, lectura,
  denegación, secreto de recuperación) y su borrado: cero filas supervivientes de `audit_log` comparten id con una
  vaciada. La medida no cubre los actos de **otros** sobre ella: la prueba con código de recuperación con la que un
  administrador autoriza el borrado (`SECOND_FACTOR_RECOVERY_CODE_USED`, con él como recurso) conserva el id de esa
  petición, que lleva a la línea de acceso con el id real, y la evidencia del mismo actor y segundo guarda el
  seudónimo. No se vacía: la línea de acceso ya lleva hora y una ruta única, así que empareja con la evidencia sin
  ese id, y quitarlo exigiría que la verificación compartida del segundo factor supiera qué ruta la llama.
  Descartado ampliar el `UPDATE` a «toda fila con ese id»: bloquearía filas fuera de la unión que
  `AuditSubjectRowLock` adquiere en orden, y quitaría a terceros su pivote. **Lo que queda** —eventos que no nombran
  a la persona y emparejamiento por hora— está en `PRODUCTION_SECURITY_CHECKLIST.md` §7.
  **Mitad detectiva.** `audit:gdpr:reconcile-erasures` da una cuenta por log. En `audit_log`, las filas con
  `correlation_id` no nulo que llevan `actor_erased` o `resource_erased`, o cuya acción es de evidencia. En
  `event_store`, las que conservan la clave y nombran un `anonymized_actor_id` de la evidencia —que no se poda nunca, y
  un seudónimo es un UUID recién acuñado— o son de un evento `StoredUncorrelated`. Sin falsos positivos por
  construcción: las marcas sólo las suben esas dos sentencias, que vacían la columna a la vez, y ningún escritor
  inserta con una marca a `true`. Medido con 200 000 eventos y 200 borrados: la cuenta de `event_store` se responde por
  índices en 0,7 s, una vez al día. Las filas anteriores a esta regla las vació, en los dos logs, la migración que hizo
  *nullable* la columna. Una versión anterior escribiendo durante un despliegue solapado sí se reporta, y con razón;
  la reparación es la misma sentencia de la migración, en [`deployment-guide.md`](../deployment-guide.md), *Rollback*.
  Descartado: aceptar el residuo —la supresión se anunciaría irreversible mientras un log conserve la línea—.
  Descartado: quitar la cabecera del log de acceso —cierra un sumidero de tres (quedan Sentry y los logs de la
  aplicación) y cuesta el salto del id que reporta un cliente a su línea—. Coste aceptado: esas filas pierden el
  pivote «Follow this correlation».
- **`resource_id` no es identidad del sujeto borrado, y su borrado es del contexto dueño.** Esta política
  de auditoría anonimiza el eje de *actor* y aporta el `UPDATE` del eje de recurso, pero no decide qué
  tipos denotan personas: si un recurso representa **directamente** a una persona física, su borrado GDPR
  es responsabilidad del bounded context dueño del recurso, que es quien lo encadena.
  **Consecuencia, de obligada lectura antes de auditar un recurso-persona:** una fila cuyo actor pueda ser
  *la misma persona* que su recurso queda, tras el borrado, con el seudónimo fresco en `actor_id` y el id
  real en `resource_id` — un **crosswalk reversible** que re-atribuye todas las demás filas anonimizadas de
  esa persona, porque `resourceId` es filtro indexado del API de lectura y `ADMIN` tiene `auditTrail.read`.
  `GDPR_SUBJECT_ERASED` se libraba **solo** porque el auto-borrado está prohibido, así que su actor nunca es
  el sujeto. Ya no depende solo de eso: esa fila **nombra** al sujeto como su recurso, y el anonimizador de
  recurso reescribe su `resource_id` en la misma transacción, así que el crosswalk queda cerrado por los dos
  lados. Se descubrió al intentar auditar `ChangeUserRoles`, donde el auto-cambio de roles hace
  `actor_id == resource_id`.
  **Mecanismo (la asignación se mantiene, no se revierte).** El eje de recurso lo borra el contexto dueño
  a través de `AuditResourceAnonymiser::anonymise(AuditResource, $pseudonym)`: este módulo aporta el
  `UPDATE` y **nunca** aprende qué tipos denotan personas — el tipo lo pasa el llamador. `Iam` lo encadena
  dentro de la transacción que ya posee (`FulfilIdentityErasure`), con **el mismo seudónimo** que el eje de
  actor, de modo que una persona no se parte en dos identidades anónimas. Puerto separado del de actor a
  propósito: D15 mantiene ambos borrados como operaciones distintas, así que la interfaz de actor no crece
  un verbo de recurso y su CLI sigue siendo de un solo statement.
  **Asimetría de columnas, load-bearing.** El paso de recurso escribe `resource_id`, `resource_erased` y
  `correlation_id = NULL`, y
  **no toca** `actor_id` ni `actor_erased`; tampoco `ip`/`user_agent`, **salvo cuando
  `actor_type = anonymous`**. Es una sola regla leída con precisión, no una regla con un parche: una fila que
  nombra al sujeto *suele* haberla escrito otro (un admin actuando sobre él), y redactar eso destruiría la
  evidencia de un tercero y lo marcaría falsamente como actor borrado. La regla se apoya en **saber de quién
  es** el dato: es del actor identificado, y no del sujeto. Con un actor jamás identificado no se sabe, y esa
  es toda la diferencia: la dirección es la del solicitante, que en estos dos escritores puede ser el propio
  sujeto provocando su bloqueo o su recuperación, o un extraño haciéndoselo. La fila no guarda discriminante
  y el statement no puede inventarlo. **Hoy tampoco se sella ninguno en escritura**, y acuñarlo sería su
  propio cambio con su propio coste: el solicitante está sin autenticar y solo aporta una identidad
  *reclamada*, así que el único candidato es una heurística —¿coincide la dirección con alguna que el sujeto
  haya tenido en `iam_session`?— pagada haciendo que el escritor de auditoría lea PII de otro contexto en el
  momento de la captura. Sopesado y no tomado; no imposible. Se **yerra hacia el borrado**.
  **El coste, dicho y no escondido:** cuando el solicitante era un extraño —un atacante bloqueando a una
  víctima— su dirección se destruye también. Lo que sobrevive es el **hecho y no el valor**, aunque no por la
  razón que parece: `ip` **sí** la influye el cliente —`getClientIp()` honra `X-Forwarded-For` desde
  cualquier salto dentro de `SYMFONY_TRUSTED_PROXIES`—, pero Symfony descarta todo valor reenviado que
  falle `FILTER_VALIDATE_IP`, así que el centinela en concreto no es forjable en esa columna. Un centinela
  ahí solo puede venir, por tanto, de uno de los dos pases, y `actor_erased` los distingue (`true` el de
  actor; `false` junto a `resource_erased = true` y `actor_type = 'anonymous'`, éste). `user_agent` no tiene
  ese filtro, pero el literal exacto tampoco es forjable ahí en las filas capturadas desde que se desplegó
  `AuditRedaction::neutraliseCaptured()`, que prefija `[client-supplied] ` a todo valor que equivalga al
  centinela; las anteriores pueden conservar un literal enviado por el cliente, y el mismo predicado lo
  atribuye bien también en ellas, porque cada pase sobrescribe todo valor no vacío de las columnas que
  redacta. Un investigador ve que allí
  había algo y que una erasure lo quitó. Errar al revés no es la opción segura que parece: el reconciliador
  solo lee `resource_erased = FALSE`, así que una dirección que se deje aquí es una que ninguna
  reconciliación podrá sacar nunca. **Es una capacidad nueva del insider, no una ampliada:** el pase de
  actor casa `actor_id = <sujeto>`, así que cada columna que reescribe era de la persona borrada; éste casa
  por recurso y destruye metadata de quien *actuó*, de modo que un admin borrando una cuenta atacada
  destruye la dirección del atacante — algo que ninguna acción de admin podía hacer antes.
  **Cuestión abierta, de DPO y no de código:** si esa IP es legalmente dato del sujeto cuando la
  fila no puede decir de quién es. El `CASE` vive en el `SET` y no en el `WHERE`,
  porque como filtro dejaría de seudonimizar `resource_id` en las filas escritas por un admin. `actor_erased`
  sigue intacto: D4.1 lo define como «identificado y luego borrado», y subirlo en una fila nunca identificada
  corrompe la única columna que responde si allí hubo una persona.
  **El predicado es `actor_type`, nunca `actor_id IS NULL`**, que también casaría las filas `system`. Que
  éstas no lleven metadata de petición es cierto pero *emergente*: lo sostienen dos lecturas independientes
  del mismo `RequestStack` en dos clases, sin guarda ni test que las ate. El token del enum no puede
  ensancharse en silencio como sí puede ese acoplamiento. Cada columna se guarda además contra la no-nulidad,
  para no reescribir un valor jamás capturado como evidencia de una redacción que no ocurrió. Y **no-nulo no
  basta**: `SealedAuditEntryFactory` solo comprueba `null`, así que una cabecera `User-Agent:` vacía sella
  `''`; la guarda es por tanto no-nulo **y** no-vacío.
  **Las filas del log de acceso escritas en `kernel.terminate` quedan fuera del bloqueo de `identity_user`**
  que serializa a los escritores tardíos de `Iam/Identity` (arriba, «Quién queda fuera del seam»): ninguna ruta
  declara un tipo-persona como recurso, pero una petición del propio sujeto en vuelo durante el borrado puede
  confirmar su fila de actor tras el pase de actor, y `Shared/Audit` no puede tomar `identity_user` sin cruzar de
  contexto. Esa fila la reescribe el re-barrido de D4.2 en el siguiente tick, si se confirma dentro de la hora que
  sigue al borrado.
  **Lo que este paso no alcanza, dicho para que no se lea como cobertura total:** el throttle de recuperación
  también emite filas anónimas **sin recurso** cuando la dirección no resuelve a nadie, igual que toda fila
  anónima del log de acceso. Ningún statement del eje de recurso puede casarlas —no hay sujeto al que
  encadenarlas—, y su minimización es la **retención por nivel**, no el borrado. Decirlo importa porque una
  IP es dato personal aunque nuestro esquema no la vincule a nadie: lo que las cubre es que caducan, no que
  no importen.
  **Contar las filas redactadas en `GDPR_ERASURE_EXECUTED`: pesado y declinado por el fondo, no por alcance.**
  Se evaluó publicar ese conteo junto a `anonymized_resource_rows`. Cabe en la misma ida y vuelta (CTE
  modificadora con `RETURNING` y `COUNT(*) FILTER`, presupuesto de consultas intacto), así que lo que decide
  no es el precio, y son dos razones independientes. **La primera: el número no responde a la pregunta que lo
  pide.** La fila no registra de quién es la dirección —esa es la premisa de todo este apartado—, luego el
  conteo suma las del propio sujeto y las de extraños sin poder separarlas; y como `ip` se captura en toda
  petición en vuelo, aproxima «cuántas veces este sujeto se bloqueó o pidió recuperación», no «cuánta
  evidencia ajena murió». Un dato con forma de evidencia que no lo es, en el único sitio cuyo propósito
  declarado es ser evidencia forense independiente, es peor que su ausencia. **La segunda: ya es derivable,
  y almacenarlo sería una segunda fuente de verdad.** El mismo `UPDATE` escribe el pseudónimo y la
  redacción, y `GDPR_ERASURE_EXECUTED` sella ese pseudónimo, así que las filas se recuperan por
  `resource_id = <pseudónimo> AND resource_erased AND actor_type = 'anonymous' AND NOT actor_erased AND
  (ip = '[REDACTED]' OR user_agent = '[REDACTED]')` —el brazo de `user_agent` no depende de la
  neutralización en captura: sobre filas anónimas este pase sobrescribe todo `user_agent` no vacío, un
  literal falsificado incluido, así que la consulta vale también para filas anteriores a
  `AuditRedaction::neutraliseCaptured()`; indexado, retroactivo a toda erasure aún en retención,
  cobertura que un campo nuevo no tendría—. Un entero almacenado, en cambio, sobrevive a las filas que
  cuenta: son más antiguas que la entrada de cumplimiento, luego la poda las retira primero y deja un número
  infalsificable. **Lo que esto no es:** la derivación es una consulta que nadie ha escrito todavía, no un
  invariante comprobado — el mismo estado en que sigue el *cross-check* de D4.1. Se revisita cuando exista un
  consumidor que la haga falsificable, o si la fila llega a sellar un discriminante del solicitante; y no
  antes, porque una novena clave en esa fila —un caso más de `AuditMetadataKey`, revisado como todos— gastaría
  el YAGNI con que este ADR aplazó dar a cada acción su propio conjunto tipado de claves: el vocabulario cierra
  qué claves existen y qué forma tiene su valor, no cuáles lleva cada acción.
  **Que sea del contexto dueño lo vuelve una obligación distribuida**, así que lleva su control detectivo,
  igual que el crypto-shredding lleva el suyo: `api/.audit-resource-types` clasifica cada `resource_type`
  como persona o no, y una línea `person` declara **dos** rutas —quién lo borra y qué lo atestigua—. El gate
  `make php.lint.audit-resource` rompe la build ante un tipo sin clasificar, ante un tipo-persona cuyo caso
  de uso declarado no cablea el anonimizador, y ante un testigo que no sea un escenario de aceptación con un
  solo escenario que siembre una fila del tipo y afirme que ninguna sobrevive. El testigo existe porque el
  literal del tipo-persona vive en la constante del propio fichero que la línea declara como borrador: sin él
  la vigencia de la línea se satisface con la declaración que verifica.
  `identity:gdpr:reconcile-subject-references` reporta identidades ya borradas que el rastro siga nombrando
  por su id real.
- **Sin payload sensible** en `metadata` (IDs y discriminantes, no cuerpos de entidad), invariante en la
  que se apoya el erasure: por eso **no** redige `metadata`. **Y ningún id de persona** — que es el caso
  que el trigger de revisita anticipaba. Se disparó: el borrado de identidad escribía ahí el id real del
  sujeto. Se resolvió **sin** redactor y **sin** cuarta política, moviendo ese id al eje `resource_id`, que
  ya tiene anonimizador. La asimetría es la razón: ninguna mutación de este conjunto entra en el JSON, así
  que un id de persona en `metadata` sobrevive al borrado que lo escribió, mientras que en el eje de recurso
  lo reescribe el anonimizador que ese mismo borrado ya ejecuta, en la misma transacción.
  **Lo que sostiene que no entre un id de persona sigue sin ser un gate**, y la elección está argumentada: un
  pseudónimo es un UUID indistinguible por forma de un id real, luego prohibir «UUIDs en `metadata`» rompería
  el contrato de `anonymized_actor_id` (D4.1). Lo sostiene un testigo de aceptación falsable en
  `api/features/backoffice/users/erase.feature`. **Trigger de revisita vigente:** **cualquier** camino de
  escritura que vuelva a meter un id de persona en `metadata`.
  **Renombrado de una clave (2026-12-24).** `document_references_anonymised` pasa a ser `context_references_erased`: el
  recuento es ahora la suma de lo que borra cada módulo tras `PersonReferenceErasure` (Documents y `Iam/Preferences`),
  no solo Documents; su forma (un recuento) no cambia y el desglose por módulo se imprime en la consola, no se guarda.
  Las filas de evidencia escritas antes conservan `document_references_anonymised` para siempre y se sirven tal cual,
  así que quien lea ese recuento debe leer las dos claves.

  **Lo que sí está cerrado es el vocabulario (2026-10-23).** La Regla de Tres que protegía el registro
  declarativo de claves se cumplió hace tiempo —hoy son treinta y dos claves—, y
  `AuditMetadataKey` (`Shared/Audit/Domain`) es ese registro: cada clave con la **forma** de su valor
  (`AuditMetadataShape`: un recuento, un flag, un nombre de ruta, un token del servidor, un pseudónimo, un
  scope `<Tipo>:<uuid>`, nombres de rol, los filtros de una búsqueda como `<campo>:<operador>` y nunca su valor, un instante ATOM, el diff de cambio, la operación). Lo impone
  `AuditLogEntry::create()` —clave desconocida, valor fuera de forma, o `changes`/`operation` fuera de una fila
  `change`, todo `InvalidAuditLogEntry`, sin marcador y por tanto un fallo de programación visible—, y la
  objeción de arriba a «prohibir por nombre de clave» no lo alcanza por dos razones. **Dónde:** el
  constructor es el único punto por el que pasan todas las filas, también las del capturador de cambios que
  no pasa por `log()` y las tres cuyas claves se calculan lejos de la llamada (`StoredIdentityDrift`,
  `AuditTrailReadAuditListener::metadataFor()`, el ternario de `lockedUntil`); un barrido textual de
  `log(...)` nacía ciego a ellas, y por eso se descartó el registro en fichero con gate al modo de
  `.audit-resource-types`. **Qué:** la forma, no el nombre, es lo que da contenido a la declaración —una clave
  `route` sin forma admitiría una ruta con un id dentro—. Dos formas admiten texto que el servidor no eligió y
  están nombradas como tales: los valores crudos que la sonda de integridad no pudo explicar (el operador
  repara la cadena que se le mostró) y el diff, cuyos campos personales llegan sellados. El sentido inverso
  —una clave que deja de escribirse y sigue admitida— lo lee `AuditMetadataVocabularyLivenessGateTest`.
  **Y está acotado**, como `action` y `user_agent` por su ancho de columna: 16 KiB medidos como texto JSON con
  Unicode y barras sin escapar —una cota superior de lo que guarda un `jsonb`: comillas, barras invertidas y
  controles siguen contando escapados—. El mayor `metadata` legítimo es una actualización de `Bank` con sus tres
  columnas de nombre al ancho máximo: 4 792 bytes en caracteres de cuatro bytes, unos 6,9 KB si todos fueran
  controles escapados como `\u00XX`, y un test construye ambos y los admite: la cota existe para rechazar a un productor que empiece a volcar un cuerpo o una lista, nunca a uno
  que llene sus columnas, porque una fila `change` rechazada hace fallar la escritura que la produjo. Por la
  misma razón `orphan_role_values` es una **muestra** —veinte valores de 64 caracteres como máximo, con el total
  en `orphan_role_value_count`—: su número y su longitud los decide la corrupción, y una fila rechazada por
  tamaño dejaría el rastro sin constancia de que la deriva se detectó; el listado completo lo imprime el
  comando.
  **Las dos claves de una fila `change`, y por qué ambas caben en la invariante:** `changes` —el diff campo
  a campo, con los valores clasificados `#[PersonalData]` sellados por `PiiDiffSealer`— y su hermana
  `operation`, el nombre del caso de `AuditWriteOperation` (`CREATED`/`UPDATED`/`DELETED`), que el sellado
  deja intacta. `operation` es un discriminante de la clase de escritura, no un cuerpo de entidad, y existe
  porque no es derivable del diff: un update que sólo rellena campos vacíos es indistinguible de un alta
  mirando los pares `old`/`new`. Las filas escritas antes de que el capturador la estampe no la llevan, así
  que el lector lee su ausencia como «desconocido» y nunca como una cuarta clase de escritura. No mueve la
  cuenta de «una novena clave» de más arriba: aquélla cuenta las ocho claves de la fila
  `GDPR_ERASURE_EXECUTED` **que escribe `FulfilIdentityErasure`**, no las del JSON en general — y nombrar el
  camino importa porque esa acción tiene tres escritores: el del CLI de actor escribe sólo dos claves, y el
  re-barrido de D4.2 seis —`resweep` entre ellas—, que tampoco mueven esa cuenta.
  **En el cable, un `changes` vacío —o con claves, en una fila `change`— es un objeto JSON** —`{}` cuando el
  diff queda vacío—.
  `json_decode(…, true)` colapsa `{}` y `[]` en el mismo array PHP, así que la forma la fija
  `AuditEventDetailResourceMapper`, el único mapper que sirve `metadata`, tanto para filas nuevas como para las
  históricas. Tres formas que el capturador nunca produce conservan su **forma** en el cable: una **lista no
  vacía** —envolverla la serviría como `{"0": …}`, un mapa que el cliente aceptaría ocultando la deriva—, y un
  `null` o un escalar. El mapper no las convierte en mapa ni las borra, así que la señal de corrupción llega
  intacta (su contenido no, ver abajo). El cliente no las trata igual: la lista (y un mapa con un par
  `{old,new}` mal formado) sigue rechazando el sobre entero, porque una lista en esa posición es un fallo del
  constructor del diff —pares que perdieron el nombre de campo— y degradarla a «diff ilegible» presentaría
  como dato menor una fila cuya forma ya no se puede creer; un `null` o un escalar no lleva ningún par, así
  que el cliente admite el sobre, retira
  `changes` del slot tipado y marca el detalle como **diff ilegible** (`changesUnreadable`), que el drawer
  pinta con un aviso propio y nunca como «No changes recorded» —eso afirmaría que la escritura no cambió
  nada, y para un diff desconocido es falso—. **Ninguna de las tres sirve su contenido:** sólo un mapa se
  sella por campo y ningún paso de borrado reescribe `metadata` (los anonimizadores tocan columnas; el
  crypto-shredding sólo alcanza un valor cifrado), así que un valor guardado fuera de un mapa sobreviviría
  en claro al borrado de la persona que nombra. El mapper conserva la **forma** —el escalar sigue escalar,
  la lista sigue lista con la misma longitud, `null` sigue `null`— y sustituye cada valor por
  `AuditEventDetailResourceMapper::WITHHELD`, que no es el centinela de borrado porque nada se borró.
  Coste declarado: el valor crudo no está en el cable; quien investigue una fila corrupta la lee de la
  tabla.
  **Un mapa sólo se sirve en una fila `change`: el nivel es la procedencia del diff, la forma no.** Un mapa
  tiene la forma de un diff sellado lo haya sellado alguien o no, así que servir todo mapa entregaría en
  claro un `{"email": {"old": …}}` escrito por cualquier otro camino, que además sobreviviría al borrado por
  la razón de arriba. El nivel sí lo prueba, y lo sostienen tres mecanismos: sólo
  `AuditWriteCaptureListener` acuña una entrada `change` y `SymfonyAuditLogger` rechaza ese nivel;
  `AuditLogEntry::create()` rechaza la clave `changes` en cualquier otro nivel, de modo que tampoco llega a
  **guardarse** —el defecto de RGPD es el almacenamiento, no sólo el cable—; y `ChangeLevelProvenanceGateTest`
  fija el conjunto cerrado de ficheros que nombran `AuditLevel::CHANGE`, prohíbe acuñar un nivel desde un
  string y exige que `src` inserte en `audit_log` sólo a través del escritor de `AuditLogEntry`. En una fila
  que no es `change` el mapper retiene **entero** como `WITHHELD` escalar cualquier `changes` no vacío, mapa o
  lista —claves incluidas, porque vienen del mismo escritor sin sellar y una clave puede nombrar a una persona
  igual que un valor—, y el cliente lo degrada a diff ilegible. La lista conserva su forma sólo en una fila
  `change`, donde sólo puede ser un fallo del constructor del diff y el rechazo del sobre es la señal; en otra
  fila ningún constructor de diff la escribió, y rechazar el sobre escondería un registro de actividad o de
  seguridad tras el error de un escritor. Descartadas: decidir sólo en lectura (el dato seguiría guardado en
  claro) y sólo en escritura (no cubre filas ya guardadas ni las escritas por SQL a mano). Residual: una fila
  `change` escrita antes de existir el sellado o directamente en la base de datos — cerrado el 2026-11-25 en el
  lado de lectura (`AuditDiffDisclosure`): dentro de una fila `change` un campo se sirve en claro solo si es un
  sobre sellado o figura como campo no personal del tipo de recurso; el resto conserva su sitio en el diff con
  ambos lados retenidos. Lo que queda es lo que la fila *guarda*, no lo que la ruta *sirve* —
  `PRODUCTION_SECURITY_CHECKLIST.md` §7. Del mismo modo, `orphan_role_values` solo admite valores con forma de
  nombre de rol o un centinela, de modo que una celda corrupta con una dirección no llega a este JSON.

**Origen de `ip` (trust boundary).** El valor de `ip` es `Request::getClientIp()`, la misma decisión
que toma el rate-limiter de la API. FrankenPHP es el borde —ejecuta PHP dentro del Caddy que aceptó la
conexión— y prod no confía en ningún salto (`SYMFONY_TRUSTED_PROXIES` vacío en `compose.prod.yaml`), así
que es el par TCP. Sólo un despliegue con un balanceador real delante nombra ahí su dirección, y entonces
cuenta la entrada que añade ese salto. **Nunca** el `X-Forwarded-For` crudo del cliente (spoofeable).

**Input no confiable (*tainted*).** `ip`, `user_agent` y `metadata` son datos controlados por el
cliente / no confiables: deben escaparse al renderizarse en la UI admin (Epic 4) —nunca
`dangerouslySetInnerHTML` ni HTML sin escape, también en los exports—.

Descartado: misma retención para todo (incumple separación legal de seguridad vs actividad).
Descartado: borrado físico en *erasure* (destruye la auditoría de seguridad, que es justo lo que se
quiere preservar). Descartado: minimización en origen (truncar `ip` a /24·/48 y normalizar `user_agent`
al insertar) — degrada permanentemente la fidelidad forense del nivel `security`, que existe justo para
investigar; la minimización se aplica en la supresión, no en la inserción. Descartado: pseudonimizar
`actor_id` con un hash con clave (HMAC→UUID) — es reversible con la clave, así que la fila **sigue siendo
dato personal** (Art. 4(5)), y añade gestión/rotación de un secreto cuya fuga re-vincularía todos los
borrados; el "olvídame" pide romper el vínculo, no custodiarlo. Descartado: un centinela único global para
todos los borrados — destruye la correlación intra-sujeto que la traza de seguridad necesita.

### D4.1 — `actor_erased`: estado de anonimización GDPR materializado y consultable (extiende D4)

D4 fija que el *erasure* anonimiza al actor (un `UPDATE` que reescribe `actor_id` con un UUID nuevo
aleatorio y redacta `ip`/`user_agent` a `[REDACTED]`), pero **no deja una marca consultable** de que
la fila quedó anonimizada: tras el borrado `actor_type` sigue siendo `user` (D7) y `actor_id` es un
UUID válido cualquiera — indistinguible de un actor normal. El *tell* que queda (`ip`/`user_agent =
[REDACTED]`) vive en campos que el read model de investigación (D5) expone **solo en el detalle**, no
en la fila del timeline. Y la implicación va **en un solo sentido**: el borrado de actor escribe siempre
ese centinela, pero verlo no prueba que haya habido un borrado de actor. El paso de recurso lo escribe
también sobre filas de actor anónimo (D4), donde significa
`resource_erased = TRUE ∧ actor_type = anonymous ∧ actor_erased = FALSE`. Son dos rutas de mutación que
comparten un centinela normativo, no una cuarta política; el conjunto de D4 sigue cerrado en tres. La UI
de investigación debe mostrar al actor anonimizado **como tal también
en la fila**, **sin** subir `ip`/`user_agent` (PII de mayor sensibilidad) a la fila esbelta.

**Decisión.** Se materializa un booleano **`actor_erased`** (`NOT NULL`) en `audit_log`, **fijado en
el mismo `UPDATE`** del erasure (junto al remint de `actor_id` y la redacción de `ip`/`user_agent`), y
expuesto por el read model de `Backoffice/Audit` (D5) tanto en la fila del timeline como en el
detalle. Es un **tercer eje** del registro —la *disposición / ciclo de vida* del actor— **ortogonal**
a `actor_type` (D7, *quién*) y a `level` (D4, *qué clase de auditoría*). Como el resto de columnas de
`audit_log`, **no lleva default de columna** (la abstracción de esquema no lo expresa y un default
vivo provocaría drift en `make db.diff`): el writer la inserta en `false` y el erasure la fija en
`true` — el mismo patrón "el writer aporta todo valor" que ya gobierna `level`/`actor_type`.

**Por qué materializar un hecho derivable.** `actor_erased` es derivable en principio, pero se
**materializa** (no se deriva en lectura) porque: (a) se conoce y se fija dentro de una mutación que el
erasure **ya ejecuta** (coste de escritura ~0); (b) la lectura —el timeline— es la **consulta más
caliente** del subsistema y debe tener **cero derivación**; (c) es un hecho *compliance-critical* con
**asimetría de falso negativo** (mostrar como identificable a un sujeto borrado es el peor resultado),
así que conviene un **único punto de escritura testeable**. Es una decisión de *materialización*
(snapshot de un hecho barato de derivar, por rendimiento de lectura + autoridad en escritura), no de
normalización.

**Atomicidad.** El flag vive en el **mismo `UPDATE`** que el remint de `actor_id` y la redacción de
`ip`/`user_agent`, **no** en el paso de auto-auditoría. Ese `UPDATE` y la entrada `GDPR_ERASURE_EXECUTED` comparten ahora transacción (D4); el flag
en el `UPDATE` de redacción sigue siendo lo que lo hace correcto aun si algún día se separaran: una caída
antes del self-audit dejaría las filas **correctamente marcadas**. Derivar el estado (alternativa descartada abajo) convertiría esa misma ventana de caída
en **falsos negativos**.

**Evidencia independiente + comprobación de integridad.** `GDPR_ERASURE_EXECUTED` se conserva como
**evidencia forense independiente** (no como fuente de verdad de la UI): registra el pseudónimo
resultante en `metadata.anonymized_actor_id` —**parte del contrato de ese evento**, no una clave
incidental—, con `actor_type = system` (el actor del borrado es el proceso operador, **no** el sujeto;
nunca el id original). Esto habilita un *cross-check* reconciliable: todo `actor_erased = true` ⟺
existe un `GDPR_ERASURE_EXECUTED` con ese pseudónimo; una divergencia es una violación de integridad
**detectable** (p. ej. desde un job de mantenimiento), no un acoplamiento (la UI no deriva del evento).

**La clave la escriben las DOS rutas**, y decirlo aquí es la mitad que faltaba: el CLI operador
(`EraseActorAuditTrailCommand`) y la supresión por HTTP (`FulfilIdentityErasure`). Mientras la segunda
escribía solo conteos, el ⟺ de arriba era insatisfacible para toda identidad borrada por la ruta
principal, y nada lo señalaba: el contrato vivía en este documento y en un solo llamador. El *cross-check*
sigue sin implementarse como job — lo que existe es la clave sobre la que construirlo.

**Invariante (protegido por test).** Tras el erasure debe cumplirse **siempre**:
`actor_erased = true ∧ actor_id ≠ original ∧ ip = '[REDACTED]' ∧ user_agent = '[REDACTED]'`.

**Naming.** El campo se llama `actor_erased` (no `anonymized`) para no colisionar con
`actor_type = anonymous` (D7) — un actor **nunca identificado** (ruta pública), categóricamente
distinto de uno **identificado y luego borrado**. La columna nombra la *causa/ciclo de vida*; la UI
rotula el *estado legal resultante* («anonymized (GDPR) · not identifiable», en inglés como toda la
copia renderizada) y **nunca** muestra el
UUID nuevo como un id.

**No es PII.** El flag es un booleano: por eso viaja en la fila esbelta del timeline sin necesidad de
subir `ip`/`user_agent`. Filtrar por `actor_erased = true` **no** reidentifica al interesado (útil para
auditorías de cumplimiento).

Descartado: **derivar de `ip = '[REDACTED]'`** — invierte la dirección de dependencias (el read model
pasaría a depender de un centinela interno del erasure) y exigiría subir `ip` a la fila o derivar el
bool en la consulta. Descartado: **derivar de la existencia de `GDPR_ERASURE_EXECUTED`** — acopla la
lectura al nombre de la acción y a cómo quedó registrada, introduce **múltiples** falsos negativos
(rename de acción, migración histórica olvidada, fallo del self-audit) y mete un `JOIN`/`EXISTS` en la
consulta más caliente. Descartado: **no exponerlo y resolver solo en el detalle** — induce al
investigador a leer un sujeto borrado como identificable (peor que una columna de más). Descartado:
**codificar la anonimización en `actor_type`** (un valor `erased`) — destruye la información forense de
*qué tipo* de actor era (`user` vs `api_key`) y conflagra el eje «quién» (D7) con el eje «ciclo de
vida», justo la mezcla de ejes que D7 evita.

**Trigger de revisita.** Cuando aparezca un **segundo** evento de cumplimiento
(`GDPR_EXPORT_COMPLETED`, `GDPR_ERASURE_FAILED`, …), introducir una **estructura tipada** para esos
eventos en vez de confiar en un vocabulario compartido por todas las acciones —`AuditMetadataKey` (D4)
cierra qué claves existen y su forma, no cuáles lleva cada acción— (hoy YAGNI: un solo evento de cumplimiento).

### D4.2 — Re-barrido diferido de los pases de borrado (enmienda D3.1 y D4)

**Contexto.** Los pases del borrado (D4, D4.1 y el del log de negocio de
[`event-store-and-projections.md`](event-store-and-projections.md), D12) reescriben las filas que **existen**
cuando corren. Una petición que cargó al sujeto antes de que desapareciera su fila de identidad puede confirmar
otra después. Tres rondas de revisión encontraron cada una escritores nuevos, así que aceptar «la lista» dejó de
ser un control. Los de sesión —`StartSession` y las revocaciones, en `event_store` e `iam_session`— quedan
serializados con el borrado (`SessionSubjectLock`, y el borrado purga las sesiones antes del log de negocio; un re-login que revoca la fila correlada de otra identidad queda serializado con el borrado de esa dueña sólo por el bloqueo de la fila); la
clase viva es el log de acceso y los cuatro escritores de auditoría del borde de la petición en el eje de actor.

**Decisión** (Sergio, 2026-10-21; un registro anterior la fechaba el 2026-10-06, sin rastro de que la tomara él). El borrado inserta al sujeto en `identity_erasure_resweep` dentro de su
propia transacción, y sólo si su identidad estaba viva —la misma condición que el pase de `event_store`, que
casa por valor sobre cualquier agregado—. `ResweepErasedSubjects`, cada **5 minutos** en el schedule
`identity_maintenance`, repite para cada sujeto aún programado —una **hora** desde que el borrado construyó su
fila, hasta el primer tick con éxito tras cerrarse— los pases de actor, recurso, log de negocio y sesiones, una transacción por sujeto, en el orden de bloqueo del borrado (auditoría, sesiones, log de negocio). El tick que cierra la ventana barre
una última vez y borra la fila en la misma transacción. Un sujeto que falla no detiene a los demás: el fallo se
captura por sujeto, el tick sigue y al final lanza una excepción que cuenta los fallos sin citar su texto —un
mensaje del driver podría llevar el id—; el sujeto que falló conserva su fila y se reintenta en el siguiente tick.
Si el fallo terminara el tick, como los sujetos van del más antiguo al más reciente, uno persistente dejaría sin
barrer a todos los posteriores y sus ids sobrevivirían a la ventana. Cubre la **clase**, no una lista: da igual quién
escribió la fila.

- **No añade mutaciones.** Los pases son los de D4 y D12, sin cambios e idempotentes —un segundo pase sobre
  tablas limpias no casa nada—, así que el conjunto cerrado de `SanctionedLogMutationGateTest` no crece.
- **Pseudónimo nuevo por tick**, nunca el del borrado: arrastrarlo exigiría guardarlo junto al id real, que es
  la tabla de mapeo que D4 prohíbe aunque viva una hora. Coste aceptado: una fila tardía no enlaza con el resto
  del rastro anonimizado del sujeto.
- **Evidencia (D4.1).** Un tick que reescribe algo escribe `GDPR_ERASURE_EXECUTED` con
  `anonymized_actor_id` y `resweep: true`; uno que no reescribe nada no escribe nada. Como en el borrado de un
  sujeto que nunca actuó, ese pseudónimo puede no figurar en ninguna fila `actor_erased` —un tick que sólo borró
  sesiones o reescribió eventos—: D4.1 se cumple en el sentido fila → evidencia, no en el inverso. Esas filas
  son evidencia de `AuditErasureEvidence::ACTIONS` y la poda no las toca nunca: un borrado puede sumar hasta una
  por tick de su ventana (trece), y como no llevan recurso ni comparten pseudónimo con el borrado, no se pueden
  atribuir a él. Es la consecuencia directa de no guardar el mapeo, no un descuido.
- **La fila pendiente guarda el id real** hasta el primer tick con éxito tras cerrarse su ventana: una hora y
  hasta un periodo con el scheduler sano, más mientras su barrido falle o el scheduler esté parado. Es una referencia a persona con
  dueño de su borrado (el re-barrido) en `api/.person-reference-policy`, y su fuente detectiva sólo lista las
  filas que superan dos ventanas: una fila en ventana es el instrumento del propio borrado, y listarla daría una
  falsa divergencia por cada borrado.
- **Un segundo borrado del mismo id reinicia la ventana** (`ON CONFLICT (subject_id, organization_id) DO UPDATE`) en vez de fallar
  sobre el índice único: una identidad recreada con un id fijo —fixtures, seeds— y borrada otra vez dentro de la
  hora tumbaba el borrado con el id del sujeto en la línea `DETAIL` del driver, es decir, en la respuesta y en el log.
- **Programado, nunca encolado.** El mensaje no lleva payload; un id de persona en un transporte es lo que
  `api/.persistent-transport-policy` prohíbe.

- **A re-sweep may be of one organization** (2026-12-29). Somebody removed from an organization who keeps their account is
  scheduled with it, and swept in its rows alone, inside `OrganizationScope::within()`, so the entry is that
  organization's. The key is `(subject_id, organization_id)`, `NULLS NOT DISTINCT`: an erased account and each organization
  left have a window of their own. It is forgotten without sweeping when the person is a member there again, or was invited
  again. The first run of a tick holds nobody; one that finds rows is undone and done again holding the person, 5 s at most for
  the lock, because signing in anywhere waits for that row and nearly every tick finds nothing. Discarded: one row for each person, where the second act would overwrite the reach of the
  first. One that outlives two windows is reported by the control of each organization, by its age, whether or not the
  account exists. Discarded: the source of the first control, which only lists people who are gone.

**Lo que no cubre:** una fila confirmada más de una hora después del borrado —la hora cuenta desde que la fila
pendiente se construye dentro de la transacción del borrado, no desde su commit—. Ni Caddy, ni Postgres ni
`max_execution_time` (que en un worker de FrankenPHP sí cuenta la espera en base de datos, pero sólo corta cuando la
espera termina, con la sentencia ya ejecutada) acotan una petición, y un timeout de Postgres
tampoco lo arreglaría: los escritores de `kernel.terminate` insertan en autocommit tras responder, fuera de toda
transacción, así que la hora es un margen, no una garantía. Tampoco repite las purgas de tokens de reset,
secretos de recuperación, membresías e invitaciones: sus escritores contienden con el borrado sobre
`identity_user` o `iam_invitation`, y cada una de esas columnas tiene su propia fuente detectiva. Registrado en
`PRODUCTION_SECURITY_CHECKLIST.md` §7.

**Revierte** el «Descartado: barrido periódico que re-anonimiza» de D3.1, sólo para esta clase. Allí había una
cola que retirar, y retirarla cerraba la ventana. Aquí no hay cola: la alternativa era aceptar sin límite una
enumeración que ya falló tres veces. La convergencia eventual acotada a una cadencia sustituye a esa aceptación;
no sustituye a ningún invariante que existiera.

Descartado: **bloquear en el sumidero** (cada escritor toma `identity_user`). El escritor llega al sumidero
reteniendo filas de sesión mientras el borrado bloquea primero `identity_user`, así que el orden se invierte y se
abre un interbloqueo; además serializa cada petición de cada usuario. Descartado: **sólo un gate de
completitud** sobre la lista de escritores. Prueba que la lista está escrita, no que esté completa, y su
incompletitud es justo el defecto. Descartado: **una huella del id** en la tabla pendiente. El espacio de ids es
enumerable, así que es un oráculo de re-identificación (D3.1). Descartado: **un mensaje diferido** por sujeto.
Pondría un id de persona en `messenger_messages`, con reintento y transporte `failed` incluidos.

### D5 — Ubicación: backbone en `Shared/`, consulta en `Backoffice/Audit/`

- **`Shared/`** (transversal a todos los contextos): puerto `AuditLogger` (seam), mensaje interno
  `RecordAuditEntry`/modelo `AuditLogEntry`, `ActorContext`, `AuditPolicy` genérica, el subscriber de
  captura, el adaptador de storage y el transporte `audit`.
- **`Backoffice/Audit/`**: read model de investigación — timeline, filtros (actor / fecha /
  recurso), proyecciones, UI admin. **Backoffice no escribe auditoría, solo la consume.**

Respeta el gate de aislamiento de contextos (`make php.lint.bounded-context`): `Erpify\Shared\…` es
siempre importable; la captura no entra en el `Domain/` de ningún contexto.

Descartado: todo en `Backoffice` (la captura es transversal, la disparan todos los contextos).
Descartado: todo en `Shared` (la vista/consulta admin es una feature de negocio, no kernel).

### D5.1 — A record's own history reads the two existing routes; no third one

The history section on an audited record's page (`<RecordHistory>`, Bank and BankAccount) is the timeline
narrowed by `resourceType` + `resourceId` + `level = change`, and each entry's diff is the event route, read only
when that entry is opened. So it inherits, without restating them, the permission (`auditTrail.read`), the
closed-by-default diff disclosure, the erasure flags and the `AUDIT_TRAIL_READ` self-audit row.

- **The filter is index-served by what already exists.** `audit_log_resource_idx (resource_type, resource_id)`
  serves it; `AuditTimelineRecordPlanFunctionalTest` asks the planner over a population where walking
  `(occurred_on, id)` is the expensive plan. No migration.
- **Discarded: a route returning a record's entries with their diffs inline.** It would put the JSONB diff on a
  paginated path the timeline keeps slim on purpose, and give the disclosure rules a second route to hold. It
  would also change what the trail records: today each diff read is one `AUDIT_TRAIL_READ` row naming the event,
  and a bundled page would either write one row for many events or none per event.
- **Discarded: reading every diff of the page on load.** Ten event reads per visit means ten self-audit rows
  nobody asked for, on every visit to a business page.
- **The section starts closed, and each thing is read once** (director under the owner's delegation,
  2026-12-24). Visiting the page already writes one `activity` row for the record (the access-log hook on
  `GET /banks/{id}` and `GET /bank-accounts/{id}`); opening the history adds a second row, at the `security`
  level, and each opened diff one more. `ADMIN` holds `auditTrail.read`, so a section that loaded with its page
  would write that retained row on every administrator visit. After its first opening the list, and each
  entry's diff, stay loaded while hidden: Hide → Show reads nothing. A re-read is always an explicit press
  (Retry, Reload history, Load more). Discarded: exempting this read from the self-audit (the trail would then
  be readable, a record at a time, with no trace).
- **A write to the record while its history is open raises a notice, not a re-read** (same delegation). The
  entries stay, "This record changed since the history was loaded." appears with a "Reload history" button, and
  only that button reads again. Discarded: re-reading on every change (one audit row per remote edit) and
  collapsing the section (loses what the reader was looking at). The signal is the record's `updatedAt`, which
  has second precision: two writes within one second raise no notice for the second.
- **A page that says more exists and names no link is malformed, never the end** (same delegation). The section
  says it shows the most recent entries and points at the audit screen; it never says "all". A `next` link the
  client refuses (not same-origin, or not the timeline route) ends the same way.
- **`level = change`, not every level.** The reads of a record (`activity`) share its resource name and would
  bury the writes; the section links to the audit screen filtered to the record, which shows all of them.
- **`BankAccountEvidence` rows are not part of an account's history.** They are filed under their own resource
  type and id, and the filter is an equality on one record. Reaching them needs a parent reference the row does
  not carry.

### D5.2 — The timeline leaves as CSV, whole or not at all

`GET /backoffice/audit/timeline/export` takes the timeline's own query (`SearchQuery`), permission
(`auditTrail.read`) and read model, so it has no column, filter or person the screen does not show. Nothing is
stored or queued (director under the owner's delegation, 2026-12-25).

- **One snapshot, walked twice.** The first walk renders the file only to measure it; then the export is recorded;
  the second walk sends the same bytes. Every refusal (an invalid filter, the cap, a database that is failing or too
  slow, an export that cannot be recorded) therefore precedes the first byte, and memory stays at one page. Both walks read one
  `REPEATABLE READ READ ONLY` transaction, so a row written meanwhile is in neither.
  Discarded: a `COUNT` and then one walk (it bounds the rows but not the bytes, so nothing could be declared);
  spooling to a temporary file (a stored copy of personal data, which the decision above excludes).
- **The size is declared, because the status cannot be changed.** A failure after the first byte can only end the
  body short; the exact `Content-Length` is what makes that visible, and the client refuses a file of another size
  or of none. `Cache-Control: no-transform` keeps the header: the edge drops it from a response it compresses.
  Discarded: a trailing marker row (every consumer of the CSV would have to know it).
- **A dedicated connection.** On the request's own, the snapshot's transaction would hold the row that records the
  export, and roll it back with a broken transfer. Discarded: a second connection declared in Doctrine's
  configuration (migrations, schema tools and tests would all see it for one caller).
- **Each party is bounded by the one that can stop it** (director under the owner's delegation, 2026-12-26).
  - *A slow database*: 30 s per statement (`statement_timeout`) and 60 s for the measuring walk, checked in PHP
    between rows, which answers 503 `audit-export-too-slow`. A single statement that runs out is a 500. Neither is
    recorded, and neither has sent a byte.
  - *A snapshot held open*: five minutes (`transaction_timeout`), so it cannot hold back vacuum.
  - *A client that reads slowly or not at all*: 120 s, plus what the bytes already sent take at 64 KiB/s. It is a
    `write_timeout` with a minimum rate that the edge sets on this route alone (`Caddyfile`,
    `SlowTransferDeadlineGateTest`). Only the edge can do this: a PHP thread blocked in a write runs no PHP, so neither
    its time limit nor the database's frees it on time. The edge's own idle limit (60 s) starts again at every write,
    so a client at 1 KiB/s over HTTP/1.1 held the thread for 216 s and ended in a fatal that restarted the worker.
    Under HTTP/2 only that stream is reset, and a Mercure subscription on the same connection goes on. A client that
    keeps the pace is never cut by it. Discarded: a longer `write_timeout` with no rate, which only makes the idle
    limit longer.
  - *PHP's own time limit* is re-armed at every page above the snapshot's, so its fatal, which skips every `finally`,
    is the last resort and not the mechanism. The configured value is restored when the next request starts, because a
    worker thread keeps whatever the previous request set (`RestoreTimeLimitListener`).
- **One export at a time per identity, two across the deployment**, refused as 429 `rate-limited`: advisory locks taken
  inside the snapshot's transaction, so they end with it whatever happens to the process. Two exports beside the four
  concurrent uploads (`UploadLimits::MAX_STREAMING_GLOBAL`) are six of production's eight worker threads. The two
  page renders that may run at once (`PreviewPolicy::MAX_CONCURRENT_RENDERS`, seconds each) could take the last two,
  and document reads are counted by no limit, so the sum is not a ceiling on every long transfer. Discarded: a type of its
  own (the recovery is the same, wait and repeat, and the title says which limit was met); a counter in the cache (a
  killed process would leave it raised).
- **50 000 entries at most, then a refusal** — 422 `audit-export-too-large`, under the marker every search refusal
  uses, telling the person to narrow the dates. Never a cut file: a partial trail that looks whole is the worst
  outcome for evidence. Discarded: 413, which speaks of the request's body.
- **`AUDIT_TRAIL_EXPORTED`, at the `security` level, for a file that was served**: who, the filters as
  `field:operator` (`exported_filters`) and the number of entries (`exported_rows`). It is `ordinary` and not erasure
  evidence, so it is pruned with its level (director, 2026-12-26). The separator is not recorded: it changes no datum. Never a filter's value, which can be a person's id in the one column no
  erasure rewrites. A refused export writes no row, because nothing left; one cut off after the first byte keeps its
  row, because part of it did.
- **Ten exports per identity every ten minutes**, spent before anything is read. An attempt refused by the search, by
  either concurrency limit, by the cap or by a slow database has spent its turn. A `HEAD`, a request another site
  started and one whose query does not map onto its DTOs are refused earlier and spend nothing.
- **Another site cannot start an export.** The session cookie travels on a cross-site navigation, and this `GET` writes
  a row and spends a budget, so a request whose `Sec-Fetch-Site` is not `same-origin` is a 403. A client that sends no
  such header (a script) is served.
- **The CSV is for a machine first.** RFC 4180 with CRLF, UTF-8 with a BOM, and the API's own column names in the header,
  in one language: `occurredOn` (ISO 8601 with offset), `level`, `action`, `actorType`, `actorId`,
  `correlationId`, `resourceType`, `resourceId`, `actorErased`, `resourceErased` (`true`/`false`). A cell that a
  spreadsheet could read as a formula is prefixed with `'`, the Unicode signs a spreadsheet may fold into `+`, `-`, `=`
  and `@` included.
- **The caller names the separator**: `separator=comma|semicolon`, the comma by default, anything else a 422 (director
  under the owner's delegation, 2026-12-26). A spreadsheet opens a CSV on its locale's list separator, so the screen
  asks for the semicolon when its language is Spanish. It is a member of its own and not part of the search: it
  chooses no entry. Discarded: the comma alone, which Spanish Excel opens as one column; inferring it from
  `Accept-Language`, which gives one URL two formats; a `sep=,` first line, which only one program understands and
  every parser reads as a row.
- **The file carries no entry id, and an erased axis carries no identifier** (director under the owner's delegation,
  2026-12-26). The id survives anonymisation, so one column would join a file made before an erasure to the trail made
  after it, and the pseudonym of that row is the pseudonym of every row of that person. An erased actor or resource
  is an empty cell and its `true` flag, as on the screen. **What this does not remove:** the instant, to the
  microsecond, and the action still match most rows of an older file to the live trail. **What identifies a row now:**
  nothing by itself; the instant, the action and the resource together point at one entry almost always, and two
  entries may be equal in every column.
- **A file is outside every erasure** (`PRODUCTION_SECURITY_CHECKLIST.md` §7), and the screen says so beside the
  button.

### D5.3 — An organization reads its own trail, and nobody reads the rows of none

`audit_log.organization_id` says whose a row is, and `NULL` means nobody's: [`tenancy-model.md`](./tenancy-model.md) D7
is the owner's answer to who sees those (no organization, and not the platform operator). The rest is (decision by director
under the owner's delegation), 2026-12-29.

- **The database stamps the row from what holds it.** `DbalAuditLogWriter` writes `current_organization()`, the function the
  policy compares with, so a row cannot name an organization other than the one its connection acts for. No producer
  chooses, and `AuditMetadataKey` gains no key. Discarded: passing the id from PHP, a second source that can
  disagree with the first, which the policy would turn into a failed write.
- **A row about a person takes that person's organization**, not the one of whoever's request or tick it is. A lockout, a
  throttled recovery, a second-factor code, a redeemed recovery secret and the notices a schedule sends about one account are
  written through `RecordIdentityAudit`, which reads the membership and writes the row inside `OrganizationScope::within()`.
  Their administrators are who has to act on them. A person with no membership, or with several, names none, and the row
  stays whose the unit of work is. The lookup is one statement that only a known address would pay, so on a sign-in the row
  of a lockout is written after the response, as that of a throttled recovery already was. Discarded: leaving them to nobody,
  which hides from an organization that one of its accounts was locked; one row per membership, which counts one event
  several times.
- **`GDPR_ERASURE_EXECUTED` counts what its reader may see** (2026-12-29). In the trail of an organization it counts the rows
  of that organization. The entry of an operator's command, and of the re-sweep of an erased account, belongs to nobody and
  counts every row. Discarded: the totals in the organization's entry, which tell it that others had the person, and how much.
- **What carries no organization**: a refused sign-in or recovery that resolved to nobody, an anonymous request, a
  schedule's row about the installation (`STORED_IDENTITY_DRIFT_DETECTED`, the re-sweep's evidence) and what a command
  that does not declare `--organization` writes about anything but one member (`audit:gdpr:erase`,
  `bank-account:gdpr:erase-subject`). The routes that answer before anybody is identified act for nobody even when a
  session of the browser is live, and `PreIdentityRoutes` lists them.
- **Rows older than the column** go to the only organization when an account did them, they describe a change or they are
  about a member, and to nobody otherwise. Discarded: giving it every row, which would publish to it the traffic D7 hides.
- **The query names the organization and the policy holds it**, over the timeline, a record's history, the export and the
  detail; the row of another organization answers like an id that does not exist. The export's own connection is given
  its organization by the same middleware. The cursor seals the organization, so one of another, or one issued before,
  is `invalid-cursor`.
- **The policy has a second arm, for the rows that name a person who is being erased.** The passes of D4 have to reach every
  organization and the rows of none, inside the erasure's own transaction, from a request whose process has no credential
  that passes the policies. `RowSecurityOrganization::reachingRowsNaming()` sets who they are on the connection for the
  length of the work; a row written under it still has to name one of them, so no row can be handed to anybody else. The
  methods that call it are pinned by `TenantContextOwnershipGateTest`. Discarded: leaving the rest to the deferred
  re-sweep, which confirms an erasure to the person before it happened; walking the organizations with
  `actingFor()`, which never reaches the rows of none; a `SECURITY DEFINER` function, which passes every policy.
- **The scheduled work uses the sweep connection**: the prune, the two reconcilers and the count of correlated entries. On
  the application's they would find nothing and report success. Each is a line of `api/.tenant-bypass-allowlist`.
- **The insert names no conflict target.** `ON CONFLICT (id)` makes PostgreSQL ask whether the writer may read the row, so
  it refuses every row of nobody.
- **Indexes led by the organization** for what a page is read by: the timeline, the action, the level and the kind of
  actor. The actor, the resource and the correlation keep theirs, whose values name a few rows whoever holds them. Over
  1.5 million rows, beside an organization of 1.35 million, a page takes under a millisecond and an actor's at most 4.2 ms.
  That population has few organizations. With hundreds the policy's `OR` made the planner sort the whole trail, up to
  85 ms for a plain page of 70,000 rows among 1,000 organizations; written as [`tenancy-model.md`](./tenancy-model.md) D15 says, a
  page with no filter, or of one action, takes under 0.8 ms at 1, 10, 200 and 1,000 organizations over 700,000 rows.
  A level an organization rarely has took 200 to 240 ms by the timeline, and takes under 0.1 ms.
- **The type of record has one too**, led like the others, since the screen filters by it alone: a type that is rare in an
  organization of 1.4 million rows and common elsewhere took 280 to 320 ms by the timeline and takes 0.1. It costs 114 MB for
  1.7 million rows and 5 µs a row written, on 90.
- **Several values of one column are read one by one** (`SeveralValues`): a list of actions, levels, kinds of actor or types of
  record, or a fragment that names several actions. The index holds the rows of each value in order and those of several in
  none, so `IN` walks the timeline, 330 to 720 ms when the values are rare in a large organization and common elsewhere. One
  descent for each value, no longer than a page, takes 0.2 ms, and 0.5 for a hundred values; twelve frequent actions go from 0.1
  to 0.5. At most 100 values, what one filter of the wire admits; a fragment that names more is asked with `IN`.
  **A hundred frequent values cost more than `IN` did**: 19 to 23 ms a page against 0.1, over 1.05 million rows of one
  organization. An export walks its pages twice: for 50,000 rows a walk takes 2 s with twelve actions and 5 s with a
  hundred, against 0.6 s with no filter, cache warm. It is the price of the rare values, which took 330 to 720 ms a page.
- **What still walks the trail**, 30 to 45 ms in an organization of 200,000 rows among 2 million and 110 to 370 ms in one of
  1.4 million among 1.7, much as before the policy was rewritten: several values beside a filter that is not a date, when few
  rows meet both; one frequent action beside a second filter few of its rows meet; and one level that is rare in the
  organization and nearly all there is elsewhere. Discarded: reading the values one by one there as well. It repairs some of
  these, and makes others that take 0.1 ms walk every row of every value: twelve frequent actions of a rare level, 1,500 ms.
- **Of the level**: the one by level replaces `(level, occurred_on)`: kept beside it, the planner took the old one for the timeline
  and discarded the rows of the others. The prune reads the new one, one descent for each organization: at most 15 ms a
  batch over 500 of them, against 0.5 to 7 ms.
- **One export at a time for each organization**, under the two of the whole deployment (D5.2), so one cannot keep the
  others from exporting. That somebody else is exporting still shows when both places are taken.
- **`action contains` is answered from the organization's vocabulary.** `LIKE` is not leakproof, so the policy runs before
  it and a trigram index is never used. Over the same rows, a fragment that matches nothing:

  | How | Time |
  | --- | --- |
  | reading the organization's trail | 650 to 770 ms |
  | the same, last 30 days only | 50 ms |
  | the distinct actions embedded in the page's query | 374 ms |
  | the distinct actions read first, then the page by equality | 1 to 6 ms, and 0.4 to 0.8 ms |

  The trigram index is dropped (47 MB). It served nobody before either: the filter lowers the column and the index did
  not (1.7 s with no policy at all). Discarded: marking the operators leakproof, which weakens every policy on the server;
  requiring a date range, which changes what the screen can ask; a prefix search, which finds less.
- **An organization with audit rows cannot be deleted**: the foreign key has no cascade. In development, loading the
  fixtures truncates `organization` and takes the trail with it.

### D6 — `ActorContext` + correlación obligatoria desde el día 1; `audit_session` diferido

Toda entrada de auditoría (`AuditLogEntry`) nace con `correlation_id` (id de request estable) —salvo la evidencia de un
borrado, y hasta que un borrado anonimice la fila (D4)— y `actor_id`
(*nullable* hoy —rutas públicas / acciones de sistema—, **no-null** en cuanto exista auth real).
Esto es lo que habilita la "reconstrucción de jornada" sin tabla de sesión: `actor_id` +
`correlation_id` + `occurred_on` reconstruyen el timeline.

Descartado **hoy**: tabla `audit_session` con ciclo de vida propio (¿cuándo cierra una sesión?) —
especulativo, sin flujo que lo pida (CLAUDE.md: "nada especulativo"). **Trigger de revisita**:
un caso de investigación que exija correlación de sesión explícita más allá de lo entregado —
`correlation_id` por fila, un eje de filtrado propio sobre esa columna, y la consulta por `actor_id`
+ rango de `occurred_on`. La primera condición que este trigger pedía (auth con sesiones) ya se
cumple: `iam_session` existe. Nunca hubo agregación por ventana temporal contra la que medir.

### D7 — `ActorContext` tipado: `actor_type` obligatorio, `actor_id` nullable según el tipo

D6 fija `actor_id` *nullable* hasta que exista auth, pero un `actor_id = null` es ambiguo: ¿ruta
anónima, proceso de sistema (cron/scheduler), API key o webhook externo? Esa fuga semántica degrada
justo la consulta forense que el subsistema existe para servir. Se cierra tipando el actor:

```text
ActorType  enum  anonymous | system | api_key | user
```

- `actor_type` es **obligatorio** en toda entrada de auditoría (nunca null).
- `actor_id` es nullable y su presencia depende del tipo.

| `actor_type` | `actor_id`       |
|--------------|------------------|
| `anonymous`  | `null`           |
| `system`     | `null`           |
| `api_key`    | `<api_key_uuid>` |
| `user`       | `<user_uuid>`    |

La tabla la impone también Postgres, no solo `ActorContext`: SQL crudo (DBAL, fixtures, Behat) escribe
`audit_log` sin pasar por él, y una fila `user` con `actor_id` NULL no la casa ninguno de los dos pases de
borrado. Dos `CHECK` con nombre: `audit_log_actor_type_check` (`actor_type` ∈ los cuatro tokens) y
`audit_log_actor_id_presence_check` (`(actor_type IN ('anonymous','system')) = (actor_id IS NULL)`, igualdad
booleana que nunca evalúa a NULL). DBAL no modela ni introspecta un `CHECK` de tabla, así que viven solo en sus
migraciones y `db.diff` no los ve; sus guardianes son `AuditLogCheckConstraintFunctionalTest`, que además falla
si `ActorType` gana un caso que el `CHECK` de tokens no admite, y `AuditLogCheckEnumTokenGateTest`, que compara
los literales de las migraciones con los enums sin base de datos. `Version20260929102251` añade esos dos; una
migración propia, `Version20260930072817`, añade `audit_log_level_check` (`level` ∈ los tres tokens de
`AuditLevel`, mismos guardianes), para que la reciba también una base que ya registró la anterior: el pruner
borra `WHERE level = :level` por cada caso del enum, así que una fila con otro token sobreviviría a toda ventana de retención. Una fila existente que
viole cualquiera de los tres aborta la migración con su recuento y la consulta que la lista; se repara a mano.

`ActorContext` (en `Shared/…/Audit/Domain`, value object de dominio, sin dependencias de framework):

```php
final readonly class ActorContext
{
    public function __construct(
        public ActorType $type,
        public ?string $actorId,
    ) {}
}
```

`actor_type` (quién) y `level` de D4 (`activity`/`security`, qué clase de auditoría) son ejes
**ortogonales**; no se colapsan. Esto **completa** D6, no lo revoca: la correlación obligatoria y el
`actor_id` nullable-hasta-auth siguen vigentes; solo se añade el discriminante de tipo.

Descartado: derivar el tipo de `actor_id IS NULL` + heurística de ruta — no es consultable, es
frágil y se rompe en cuanto entra `api_key`. Descartado: enum más rico (`cron`, `webhook`) hoy —
`system` los cubre; se expande cuando un caso real lo exija (YAGNI).

## Esbozo de esquema (`audit_log`)

```text
id              uuid v7      PK (Shared/Domain/Entity/Identifiable, id app-assigned)
organization_id uuid         NULL = de nadie (D5.3); FK a organization, sellado por la base de datos
level           enum         activity | security | change — CHECK audit_log_level_check (D7)
action          string       p.ej. BANK_ACCOUNTS_VIEWED, UNAUTHORIZED_UPDATE_ATTEMPT
actor_type      enum         anonymous|system|api_key|user — obligatorio (D7); CHECK audit_log_actor_type_check
actor_id        uuid         NULL si y solo si anonymous/system (D7); CHECK audit_log_actor_id_presence_check
correlation_id  uuid         request id estable; NULL solo en fila anonimizada o de evidencia de borrado (D4)
resource_type   string       NULL  (p.ej. BankAccount)
resource_id     uuid         NULL
metadata        jsonb        sin payload sensible; claves y formas de AuditMetadataKey, ≤ 16 KiB (D4)
ip              varchar(45)  NULL
user_agent      string       NULL
actor_erased    boolean      NOT NULL — false al insertar (writer); true tras erasure GDPR (D4.1), fijado en
                             el mismo UPDATE que el remint de actor_id y la redacción de ip/user_agent
occurred_on     timestamptz
```

`metadata` se escribe como **objeto** JSON (`DbalAuditLogWriter` coerce el nivel superior con `(object)`, así
que un mapa vacío queda `{}`). Las filas históricas que se escribieron `[]` antes de esa coerción **se aceptan
sin backfill**: reescribirlas sería una cuarta mutación sancionada sobre `audit_log` (D4) para corregir una forma
que nada lee como array, y se descarta. Consecuencia: una consulta que trate `metadata` como objeto acota por
`jsonb_typeof(metadata) = 'object'` (o compara el texto con `metadata::text`), nunca asume la forma.

`ip` se persiste como `varchar(45)` (cabe una IPv6) y no como `inet`: DBAL no modela el tipo `inet`
y ninguna consulta usa operadores CIDR/subred — solo se almacena como evidencia.

`level` y `actor_type` se persisten como `VARCHAR` guardando el `->value` de enums PHP
string-backed (`EnumType` es una constraint de Symfony Validator, no un Doctrine `Type`; no se usan
enums nativos de Postgres). Los conjuntos cerrados de `actor_type` y de `level` los refuerza cada uno un `CHECK` (D7).

Índices previstos: `(actor_id, occurred_on)` (jornada), `(correlation_id)` (request), `(resource_type, resource_id)`
(investigación por recurso), y los cuatro encabezados por `organization_id` con los que se lee una página (D5.3); el de
`level` sirve además a la retención.

## Alcance de captura — Fase 1

D2 fija el *mecanismo* (captura híbrida, la política decide); esto fija el *alcance* inicial para
que no derive en criterios por desarrollador. La `AuditPolicy` clasifica por **categoría**; los
`action` concretos aterrizan por módulo (hoy solo existe y está cableado `BANK_ACCOUNTS_VIEWED`; el
resto son ejemplos, algunos de módulos futuros, marcados con \*).

- **`activity`** — navegación a pantallas de backoffice, consultas de listado y de detalle,
  búsquedas, filtros, exportaciones.
  Ej.: `BANK_ACCOUNTS_VIEWED`, `BANK_ACCOUNT_VIEWED`\*, `CUSTOMERS_SEARCHED`\*, `INVOICES_EXPORTED`\*.
- **`security`** — `AccessDeniedException`, accesos a recursos fuera de alcance, login/logout (cuando
  exista auth), uso de API keys, elevaciones de permiso, operaciones admin sensibles.
  Ej.: `ACCESS_DENIED`, `UNAUTHORIZED_UPDATE_ATTEMPT`\*, `ROLE_ELEVATION_ATTEMPT`\*.
- **Nunca** — assets, health checks, Mercure, polling, requests técnicos y cualquier endpoint HTTP
  genérico. En particular **no** existe un `action` `HTTP_REQUEST` (sería el *log explosion* que D2
  rechaza: capturar todo y decidir tarde).

(\* `action` aún no definido; aterriza cuando exista el módulo.)

## Triggers de revisita

(a) Auth real / multirrol → `actor_id` pasa a `NOT NULL` y entra `audit_session` si hay caso. (b)
Volumen de `activity` que exija particionado temporal o un *sink* externo (deja de ser PostgreSQL).
(c) Necesidad de exponer la auditoría a un contexto cliente (hoy solo Backoffice la consume). (d)
**Eje de clasificación estable**: cuando el read model de `Backoffice/Audit` necesite dashboards,
filtros o agregaciones sobre la actividad, introducir una `category`/`activity_type`
(navigation|view|export|search…) desacoplada del texto `ROUTE_*`, en vez de depender de patrones de
cadena sobre `action` (y, de paso, *hedge* del contrato de nombre de ruta estable de arriba). **No se
añade hoy**: sin consumidor de lectura sería una columna sin lector y congelaría un vocabulario antes de
conocer las preguntas de investigación que debe responder; al estar pre-producción, añadirla entonces es
barato (sin *backfill*). La taxonomía debe **emerger de las consultas del read model**, no precederlas.

## Implementación

Subsistema transversal: su construcción es una épica propia y no se mezcla con el código de la
feature que la originó. Secuencia sugerida: (1) `Shared` — `AuditLogger` (seam) + `ActorContext` +
`AuditPolicy` + `RecordAuditEntry`/`RecordAuditEntryHandler` + escritor `AuditLogEntry` (DBAL) +
transporte `audit` + migración `audit_log`; (2) captura — subscriber `kernel.terminate` + listener
de `AccessDeniedException` (vía `security` síncrona) + `ActorContext`; (3) retención —
`AuditLogPruner` (Scheduler) + anonimización GDPR (`audit:gdpr:erase`); (4) `Backoffice/Audit` — read
model + UI de investigación. El estado de implementación vive en el issue/PR correspondiente.

**Estructura del adaptador (sellado ≠ enrutado).** El adaptador del seam separa dos
responsabilidades con motivos de cambio distintos: `SymfonyAuditLogger` (puerto `AuditLogger`)
**enruta por `level`** (activity async / security síncrono) y delega la **construcción sellada** de
la entrada en un puerto aparte, `AuditEntryFactory` (`SealedAuditEntryFactory`), que sella el
contexto de confianza —actor (`ActorContextFactory`), `correlation_id` (`CorrelationContext`: el de la
request, o el de la entrega que un worker está manejando), instante
(`Clock`) e `id`— dentro del ciclo de request. Sellar fuera del seam de enrutado, y no en un
`buildEntry()` privado del logger, mantiene cada pieza testeable en aislamiento y hace que, cuando
entre User/RBAC, sólo cambie el proveedor de actor, no el enrutado.

**Captura híbrida — decisiones de Epic 2.** El *mecanismo* de D2 aterriza así: una `AuditPolicy` pura
(`Audit/Domain`) clasifica la interacción por nombre de ruta, método y la **declaración de auditoría
canónica de la propia ruta**; los hooks viven en `Audit/Infrastructure/Http`. La vía genérica
(`AccessLogAuditListener` sobre `kernel.terminate`) deriva la `action` del nombre de ruta con prefijo
`ROUTE_` (la identidad la pone cada módulo; nunca un `HTTP_REQUEST` genérico) y se **inhibe** en rutas que
ya tienen representación auditiva canónica explícita (`backoffice_bank_account_search` →
`BANK_ACCOUNTS_VIEWED`), evitando filas duplicadas; sólo audita respuestas exitosas. La deduplicación
canónica está protegida mediante tests de comportamiento (una ruta canónica produce exactamente una fila,
una infra ninguna), no sólo por disciplina humana. **El hecho «esta ruta
tiene auditoría canónica» pertenece al módulo dueño de la ruta, no al subsistema de auditoría:** la ruta lo
declara como un *route default* interno (`_audit_canonical`, prefijo `_` = atributo de framework, nunca
argumento de controlador), el listener lo lee de los atributos de la request y lo pasa a la policy como
`HttpInteraction::hasCanonicalAudit`. Así `AuditPolicy` **no mantiene ninguna lista de nombres de ruta de
módulos concretos** —que con decenas de bounded contexts degeneraría en una *god policy*—; un módulo nuevo
que quiera auditoría canónica cambia su propia ruta, no esta clase compartida. `terminate` corre tras
vaciarse el `RequestStack`, así que el listener **re-establece la request** para que el sellado resuelva
actor `anonymous` + correlación + `ip`/`user_agent` reales, no un acto de `system`. La vía `security`
(`AccessDeniedAuditListener` sobre `kernel.exception`, prioridad > `ExceptionResponder`, puramente aditivo)
registra `ACCESS_DENIED` síncrono sellando la ruta objetivo en `metadata` para el análisis forense por
recurso (la `action` permanece de cardinalidad 1 —indexable y agregable—; la ruta es la dimensión, no el
nombre del evento); satisface el invariante de D3 escribiendo a través de `RequestBoundarySecurityAudit`,
que comprueba que no queda transacción abierta en la conexión compartida y, si la hay, rehúsa en lugar de
escribir una fila que un rollback posterior se llevaría (ver la revisión en D3). El contrato de `ip` de D4
se cumple con
`Request::getClientIp()` (misma decisión de *trusted proxies* que el rate-limiter), sellado en
`SealedAuditEntryFactory` junto con `user_agent` (recortado al ancho de columna). La frontera `^/api` que
acota ambos listeners se declara una sola vez, en `ApiRequestMatcher::PATH_PATTERN`: la misma regex que nombra
el catch-all de `access_control`, evaluada sobre el path decodificado y compartida por estos listeners y el
pipeline de errores.

**Contratos y heurísticos de la captura (endurecidos en Epic 2).** Tres supuestos que el código ya asume
y que aquí se fijan como contrato, para que una refactorización futura no los rompa en silencio:

- **El nombre de ruta es un contrato de auditoría estable.** La vía genérica promueve el nombre de ruta a
  `action` persistida (`backoffice_bank_search` → `ROUTE_BACKOFFICE_BANK_SEARCH`). Esa `action` es un
  identificador **forense e histórico** en disco: renombrar la ruta (`..._search` → `..._list`) parte la
  serie histórica de esa actividad. Por tanto, una vez que una ruta emite `activity` genérica, su nombre es
  un **contrato estable**; renombrarla es un cambio con impacto en auditoría, no una refactorización
  puramente técnica, y exige una estrategia de continuidad (alias en la consulta del read model o
  *backfill*).
- **El método HTTP es un heurístico temporal, no el modelo definitivo.** `GET ⇒ activity` asume `GET` =
  lectura segura y todo lo demás = no-actividad. Es correcto para el alcance de Epic 2, pero no sobrevive a
  `GET` sensibles (export, descarga, nómina, movimientos bancarios) ni a `POST` que son lecturas (search,
  *report-builder*, *query*). El modelo destino es una clasificación explícita
  (`SAFE_READ`/`SENSITIVE_READ`/`WRITE`), que se introduce **cuando exista el primer caso real**; hasta
  entonces el método es el discriminante consciente.
- **SLA por nivel: `activity` best-effort, `security` durable.** Además del *swallow* en el dispatch (D3),
  la captura genérica de `activity` depende de que `kernel.terminate` llegue a ejecutarse: un `SIGTERM` /
  reciclado de pod tras enviar la respuesta puede perder el registro — es una garantía estrictamente menor
  que la de un encolado dentro del ciclo. `security` es **durable** (write-before-send síncrono enganchado a
  `kernel.exception`, dentro del ciclo, con propagación de fallo): nunca depende de `terminate`. El sistema
  es, por contrato, *`activity` = observabilidad de jornada con pérdida parcial tolerada; `security` = traza
  compliance-grade*. Si en el futuro `activity` necesitara garantía de entrega, el *trigger* es revisar su
  punto de captura (hoy `kernel.terminate`, elegido por **latencia nula**) frente a la durabilidad — son
  objetivos en tensión y la elección de Epic 2 prioriza el path de request.

**Secuencia frente a auth (cerrada):** el backbone de auditoría se implementa **antes** de User/RBAC.
`actor_id` permanece nullable (`actor_type` ∈ {`anonymous`, `system`, `api_key`}) hasta que exista
autenticación; el día que entre User solo cambia el proveedor de `ActorContext` (`ActorContextFactory`)
— schema, bus, storage, retención y read model no se tocan.
