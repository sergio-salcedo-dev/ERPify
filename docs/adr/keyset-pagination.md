# ADR — Keyset Pagination & Repository Restructuring

> **Status:** IMPLEMENTATION LOCKED 2026-06-10 — shipped (epic-1, stories 1.1–1.5, PR1–PR4) · **Date:** 2026-06-10 · **Scope:** redesign of pagination to pure cursor/keyset (limit+cursor API contract, prev/next without page numbers, LIGHT/DETAILED modes, short HMAC cursor with query fingerprint, stable ordering, indexes, "jump to date", async exports) + restructuring of `AbstractDoctrineRepository` and `AbstractDoctrineSearchRepository` from inheritance to composition.
>
> Related: [`filters-search-criteria.md`](./filters-search-criteria.md) (generic `filters[]`, 2026-06-06 — closed, inherited constraints).

Registro de decisión: rationale e inventario FR/K citado por ID desde los docs vivos
([`architecture-api.md`](../architecture-api.md) y
[`runbooks/cursor-pagination.md`](../runbooks/cursor-pagination.md) describen el sistema shipped).

> **Post-freeze overrides (ciclo D-1, 2026-06-11)** — la verdad de planificación divergió de este
> snapshot congelado en tres puntos, todos implementados: repos-por-composición movidos de PR2 a
> PR3; NFR3 refinado (una columna UNIQUE no exige índice compuesto); collation a alcance de
> columna (AR23, con los refinamientos AR23/AR24). En esos puntos manda el código shipped, no este
> documento.
>
> **Cursor confidentiality (2026-12-24)** — K3 and K12 are superseded: the cursor body is sealed, not only
> signed, and the format is `v: 2`. See [Cursor confidentiality](#cursor-confidentiality-k3-and-k12-superseded).

## Contexto

Base de requisitos: especificación de paginación aportada en sesión (2026-06-10) + análisis de
código de la misma sesión (`Paginator.php` — Sonar `php:S1448`, 21 métodos; jerarquía
`AbstractDoctrineRepository`/`AbstractDoctrineSearchRepository`; `PaginatorCursor` mutable con
acoplamiento temporal), refinado con edge-case sweep y pre-mortem. El `Paginator` era un port de
`chiliz/doctrine-bundle`: se preservan sus garantías (keyset, HMAC, LIGHT/DETAILED), no su forma.

**Librerías evaluadas y descartadas (Packagist, 2026-06-10):** `silarhi/cursor-pagination` (viva,
pero iteración batch server-side: sin cursor serializado para clientes, sin `before`/`after`, sin
HMAC/fingerprint); `paysera/lib-pagination` (ininstalable: property-access ^3–^6 vs Symfony 8);
`mention/fast-doctrine-paginator` (sin release en ~2,5 años). Ninguna cubre cursores direccionales
firmados + fingerprint + versionado + envelope: mismo veredicto que el ADR de filtros — absorber
*ideas* publicadas (profile JSON:API Cursor Pagination, Zalando Rule 160, AIP-158,
use-the-index-luke), nunca código de terceros para el mecanismo central.

**Derogaciones explícitas del ADR de filtros (2026-06-06):**

1. *"Conservar `Paginator` y el contrato de respuesta tal cual"* → este ADR rediseña ambos. Se
   conservan: LIGHT/DETAILED, el seam `FilterApplier`/`SearchFieldMap`/`SortFieldMap` y la
   gramática `filters[]` (input de este diseño, no objeto de cambio).
2. *"Fallo de firma silenciado (no oráculo)"* → 422 `invalid-cursor` explícito. `hash_equals` ya
   elimina el oráculo de timing; el silencio fabrica datos aparentemente correctos (cursor
   corrupto → página 1 sin avisar), peor que la excepción.

## Requisitos

**Bloque A — paginación keyset pura (contrato público):**

- **FR1 — Wire cursor-only**: `limit` + cursores opacos; mueren `page`/`currentPage`/`pageCount`/
  `MAX_PAGE`. Decisión de producto: en un ERP se filtra/busca/ordena; el salto a página arbitraria
  se sustituye por filtros + "ir a fecha".
- **FR2 — Cursor corto firmado y ligado a su query**: payload = valores de las claves de
  ordenación de la fila frontera + dirección + fingerprint
  `hash(tenant + entity + normalizedFilters + sort + direction + limit)` — `limit` incluido;
  `normalizedFilters` canónico **sintáctico** sobre los `Filters` de dominio ya parseados, nunca
  sobre la query string. Slot de tenant constante hasta Fase H. Mismatch → 422 `invalid-cursor`.
  HMAC conservado; sin zlib (~100–150 chars).
- **FR3 — Conteo bajo demanda**: `PaginationMode` LIGHT (default, sin COUNT) / DETAILED se
  conserva; `estimatedTotal` diferido (sin consumidor).
- **FR4 — Ordenación estable**: tie-break por `id` en todo ORDER BY; `SortDirection` enum de punta
  a punta.
- **FR5 — "Ir a fecha"**: el servidor sintetiza una posición de cursor desde un valor de clave de
  ordenación — capacidad inherente del modelo; se diseña el seam, la UI es alcance posterior.
- **FR6 — Envelope nuevo**: `{hasNext, hasPrev, count?, links: {next, prev}}` con shape constante
  (`links.*` siempre presentes, `null` cuando no aplican). Breaking change asumido: el único
  consumidor es la PWA propia.
- **FR7 — Exportaciones async**: el mismo motor alimenta workers vía Messenger (batches por
  cursor, nunca OFFSET) — se diseña el seam; la feature es futura.
- **FR13 — Navegación direccional explícita**: cada página emite dos cursores independientes
  (`links.next` → `?after=`, `links.prev` → `?before=`); el cliente nunca compone
  dirección + posición. El fetch de `before` invierte el ORDER BY en SQL y re-invierte en memoria,
  contenido en el ejecutor.
- **FR14 — Sin garantía de instantánea entre páginas (documentado)**: mutaciones entre peticiones
  alteran el dataset visible. Garantía que sí se da: sin duplicados ni saltos *causados por la
  propia paginación* (la anomalía de OFFSET) y unicidad de ids intra-página.
- **FR15 — Versionado del cursor**: payload firmado con `v` (schema version). `v` = versión del
  contrato completo de serialización + canonicalización; bump ⇒ cursores anteriores → 422 ⇒
  reinicio. La compatibilidad de cursores en vuelo es decisión explícita por release, observable
  (422 en métricas vs reinicios fantasma).

**Bloque B — repositorios (herencia → composición):**

- **FR8 — Motor de búsqueda inyectable** (`DoctrineSearchEngine`): aplica siempre sort
  (`SortFieldMap`), limit y filtros; el repositorio solo aporta su query builder base con joins.
  Fuente de verdad única: el engine es el único punto que ve los `Filters` y entrega el mismo
  objeto a `FilterApplier` y al canonicalizador — el fingerprint jamás se computa re-parseando el
  wire.
- **FR9 — Repositorios sin base class de framework**: solo sus puertos de dominio +
  `EntityManagerInterface` inyectado; mueren `ServiceEntityRepository` (30+ métodos públicos fuera
  del puerto), `getEntityClassName()`, `QueryBuilderWithOptions`, `PaginatorOption`.
- **FR10 — Descomposición del `Paginator`**: `Cursor` y `Page<T>` inmutables, `paginate(): Page`
  explícito — elimina el `IteratorAggregate` perezoso que mutaba el cursor al iterar. Resuelve
  Sonar S1448 estructuralmente.
- **FR11 — Código muerto**: helpers sin llamadores eliminados; se preserva el *why* del naming
  estable de parámetros (caché SQL de Doctrine).
- **FR12 — Frontera transaccional → decisión separada, no bloqueante**: dirección preferida =
  flush en Application Service; este ADR solo garantiza no cerrar la puerta (los puertos exponen
  `save()` sin flush implícito obligatorio).

**Non-goals (tan vinculantes como los FRs):** sin normalización **semántica** de filtros (la
equivalencia semántica es incorrecta en el dominio — `amount > 100 ≢ amount >= 101` sobre DECIMAL
— y la asimetría de fallos la condena: falso positivo = 422 barato, falso negativo = datos
incorrectos con apariencia válida; evolucionarla exige ADR nuevo); sin snapshot consistency
(FR14); sin abstracción de página; sin paginación híbrida (el legacy muere en PR4); sin
degradación silenciosa del cursor.

**No funcionales:** HMAC con `hash_equals` + cap de longitud pre-HMAC; NFR26 — las cuatro causas
de invalidez (firma, fingerprint, payload, versión) producen el mismo 422 `invalid-cursor`,
indistinguibles para el cliente (fila de doc + contract test + lint gate); rendimiento — keyset
O(1) por página; sortable ⇒ índice compuesto `(columna, id)` con doble gate: contract test en CI
+ perf gate de staging con perfil uniforme y sesgado (porque `EXPLAIN` sobre tablas diminutas
miente) *(refinado post-D-1: UNIQUE exime del compuesto)*; calidad — colaboradores deterministas
readonly sin estado (criterio de review: *¿este test necesita el kernel?*); pureza — `Page` sin
imports de framework; compatibilidad — cero migraciones, breaking del envelope coordinado con la
PWA en PR3; multiempresa — slot de tenant en fingerprint y posición líder en índices reservados
para Fase H sin segundo rediseño.

## Contrato de extremos keyset (vinculante)

1. Cursor por **valores**, no por referencia: borrar la fila frontera no lo invalida.
2. Empates: el cursor transporta todas las claves del ORDER BY incluida `id`; predicado en cadena
   `col > :v OR (col = :v AND id > :i)` (DQL no soporta tuplas) ⇒ índice compuesto.
3. Envelope de shape constante: `links.*` siempre presentes, `null` cuando no aplican.
4. Página vacía (filtro, fin de dataset o fuera de rango) → 200 `items: []`, nunca error.
5. Descarte client-side de ambos cursores al cambiar `sort`/`direction`/`filters`/`limit` —
   defensa en profundidad sobre el fingerprint.
6. Fingerprint completo: tenant + entity + normalizedFilters + sort + direction + limit + consulta base
   (su forma — DQL en el ORM, SQL en el timeline de auditoría —, nunca los valores ligados).
7. Solo columnas **NOT NULL** son sortables (`NULL > x` es unknown — omitiría filas en silencio).
8. Toda invalidez → 422 `invalid-cursor`, cuatro causas indistinguibles.
9. `after`+`before` simultáneos → 422 `validation-failed` en mapping; cursor sobredimensionado →
   cap en `#[Assert]` antes de tocar HMAC.
10. Valores datetime del cursor serializados a la precisión de la columna (`TIMESTAMP(0)` ⇒
    segundos) — round-trip exacto cursor↔SQL.

## Decisiones

> Lo que estas decisiones construyen no es "paginación": es una **máquina de transiciones de
> navegación validadas criptográficamente sobre una relación ordenada mutable**. La propiedad
> residual — *navigation correctness ≠ dataset stability* — no es un bug; está acotada por FR14 y
> la semántica de affordance de K10.

| #   | Decisión | Elección |
|-----|----------|----------|
| K1  | Modelo | Keyset puro, sin números de página; next/prev + filtros + "ir a fecha" |
| K2  | Navegación wire | `after=`/`before=` mutuamente excluyentes. El param es la **única autoridad semántica**; el `dir` del payload es *integrity binding only* — se compara (discrepancia → 422), jamás se consulta como fallback |
| K3  | Formato de cursor | **Superseded (C1–C3):** `base64url(nonce ‖ XChaCha20-Poly1305(json{v, dir, values, fp}))`, cap 2560 on decode and on encode. Was: `base64url(json{…})` + `.` + HMAC-SHA256 truncado a 128 bits; cap 512 pre-HMAC |
| K4  | Fingerprint | `xxh128(canonical(QueryExecutionTrace))` — canónico sintáctico derivado de los **recibos** del trace, jamás del input; hash rápido correcto porque la integridad la da el HMAC del conjunto |
| K5  | Invalidez | 4 causas → un solo 422 `invalid-cursor`; `InvalidCursor` en familia `InvalidSearchCriteria` (NFR26 completo) |
| K6  | Envelope | Shape constante; **`null` = "navegación no posible"**, nunca omitido (`string \| null`, no opcional; prohibido `skip_null_values`; contract test del shape) |
| K7  | Puerto de dominio | `Page<T>` readonly reemplaza `PaginatedResult`+`SearchCursor`; cursores como strings opacos nullable (el dominio los trata como ids) |
| K8  | Motor | `DoctrineSearchEngine` + colaboradores puros. **Equivalencia por applied trace, no identidad por referencia**: cada etapa devuelve un recibo inmutable (`AppliedFilters`/`AppliedSort`/`AppliedLimit`) compuesto en un `QueryExecutionTrace` sellado; el fingerprint deriva solo del trace — imposible por flujo de datos fingerprint-ear algo distinto de lo aplicado |
| K9  | Repositorios | Composición pura (puertos + EM inyectado); mueren las bases y los canales laterales |
| K10 | Flags | **Semántica de affordance**: `hasNext`/`hasPrev` afirman disponibilidad de enlace, no existencia de filas (dirección navegada → trick +1; contraria → derivada). Prohibición operativa: los flags NO infieren completitud del dataset — eso es DETAILED o el seam analítico |
| K11 | Límites | `limit` default 25, techo 100. Gate semántico: el techo wire es UX, no analítica — una necesidad de lote grande dispara el seam analítico, nunca sube el techo |
| K12 | Versionado | `v: 2` (C1); bump = decisión explícita por release |
| K13 | Válvula de transición | `dev`/`staging` only (`#[When(env)]`), vida = ventana PR3→PR4, cero tests propios |
| K14 | "Ir a fecha" | Seam server-side sin estado, misma maquinaria K3/K4 |
| K15 | `before` interno | Inversión ORDER BY + re-reverse en memoria, contenida en el ejecutor, testeable pura |

**Doctrine Boundary Contract (amplía K8/K9):** *Doctrine es un motor de ejecución con efectos, no
una función determinista.* Todos los invariantes se imponen **pre-compilación**; el SQL compilado
es un **derivado NO normativo** — verificación de regresión en CI (snapshot de SQL string +
binds + ordering, nunca objetos Doctrine), jamás compatibilidad runtime. El criterio de bump de
`v` es "¿cambió la semántica observable?", nunca "¿cambió el texto SQL?".

**Row Uniqueness Contract (segundo contrato del sistema):** la corrección keyset exige que la
query produzca **cada fila lógica exactamente una vez, en un orden total determinista**. Reglas:
(a) el query builder base tiene **exactamente un root** (multi-root `from(A)->from(B)` = producto
cartesiano, prohibido) y NO une colecciones to-many en el read-path paginado —ni vía `addSelect`
ni como join para filtrar, ambas multiplican filas bajo `LIMIT`— (to-one sí; to-many → segunda
query batch, filtro to-many → subconsulta `EXISTS`) — guard runtime en el engine al sellar el trace
(`LogicException`, programmer error); (b) orden total = columnas NOT NULL + tie-break `id`;
(c) el engine jamás añade DISTINCT. "Row identity instability under stable trace" es el único
fallo que rompe keyset silenciosamente sin producir error.

**Base Query Text Contract (tercer contrato):** el fingerprint sella el **texto** de la consulta base
que escribe el repositorio — el DQL en el motor ORM, el SQL renderizado en el timeline de auditoría —, por
forma y nunca por valor ligado. Ese texto debe ser el mismo en la petición que acuña un cursor y en todas
las que lo siguen: forma fija, placeholders con nombre, ningún `JOIN`/`WHERE` condicionado por la petición;
si no, el repositorio rechaza su propia página 2 con un 422. Lo sostiene
`KeysetBaseQueryRequestInvarianceGateTest`. Los puntos de entrada son los que reciben `KeysetPaginator` en
su constructor y los repositorios son los que reciben un punto de entrada; ambos conjuntos se derivan de
`api/src` y deben coincidir con los que el gate nombra. A cada repositorio lo conduce contra Postgres por su
método de búsqueda real, con peticiones derivadas de sus propios mapas: cada campo ordenable en ambos
sentidos, cada campo filtrable con cada operador que admite, todos sus filtros a la vez, y además tamaño de
página, modo, sentido de navegación, un cursor y un id de ámbito nuevo en cada petición. Exige que el primer
texto leído de **cada** builder que el repositorio crea sea idéntico en todas, y que ninguno lleve un
placeholder posicional (`?1` en DQL, un `?` suelto en SQL; `??` es el escape de DBAL para los operadores JSON
y los literales entre comillas se descartan antes de mirar). Descartada una identidad independiente del
formato (partes normalizadas, o un token explícito por ruta): la primera reimplementa la canonicalización de
Doctrine y la segunda es un nombre que nada obliga a cambiar cuando cambia la consulta, que es la deriva que
el texto impide. **Lo que ese gate no prueba:**

1. Varía la petición, no el entorno: una consulta base que dependa del usuario autenticado, del reloj o de
   configuración pasa.
2. Observa los builders creados por el manager o la conexión inyectados. Uno construido por otra vía no se
   observa; si es el único, el gate falla por no haber leído texto, y si convive con otro observado, pasa
   sin medirlo.
3. No recorre el producto de campos y operadores: cada par campo-operador va solo y hay una única petición
   con todos los filtros juntos. Una consulta base condicionada por una combinación concreta distinta de
   esas pasa. Tampoco varía los valores de un filtro más allá de uno por tipo.
4. Lee los mapas de campos de los métodos sin argumentos del repositorio que los devuelven. Un repositorio
   sin método de filtros debe escribir `new SearchFieldMap([])` literalmente o el gate falla; un mapa
   construido por cualquier otra vía no se conduce.
5. No conduce ningún cursor acuñado válidamente: la petición con cursor lleva uno que el motor rechaza. La
   afirmación descansa en que el texto se lee antes de validar el cursor, no en haber recorrido una
   segunda página (eso lo cubren `KeysetBaseQueryScopeTest` y los tests de cada repositorio).
6. No conduce `DoctrineSearchEngine::synthesizeCursor()`, que deriva la misma identidad sobre el builder
   sin mutar; su paridad con `paginate()` la sostiene `KeysetGoToDateSeamTest`.
7. No fija el texto entre versiones: un upgrade de `doctrine/orm` o `doctrine/dbal` que cambie la generación
   de DQL/SQL re-acuña todos los fingerprints a la vez. Ese coste está aceptado y acotado — los cursores son
   efímeros: un 422 `invalid-cursor` por cursor en vuelo en ese despliegue, y recargar la pantalla reinicia
   desde la página 1.

**Pipeline del motor (fijo):** resolver sort + tie-break → aplicar filtros → aplicar limit →
**sellar trace** + fingerprint → validar cursor (intrínseco primero: firma → versión → payload →
fingerprint) → construir predicado keyset → ejecutar con trick +1 → construir `Page` + codificar
ambos cursores. Invariantes hasta el predicado; nada posterior forma parte de las garantías. Dos
capas de validación en DAG estricta: shape en mapping (`validation-failed`) → cursor contra el
trace sellado (ningún output de la capa 1 muta post-fingerprint).

**Kernel único + policies**: `KeysetPredicateBuilder` no se comparte "sin contexto" — cada policy
(`WirePaginationPolicy` hoy; `BatchIterationPolicy` cuando FR7 tenga consumidor) entrega su
configuración explícita, congelando el riesgo de *accidental coupling through reuse*.

**Diferidas:** `estimatedTotal`; frontera transaccional (FR12, ADR separado); exportaciones (FR7
deja el seam); analysis-mode navigation (trigger de reapertura: cualquier petición de subir el
techo wire); tenant real (Fase H); UI de "ir a fecha"; normalización semántica (exige ADR nuevo).

## Validación (failure-mode simulation sobre PR3, resumen)

Hallazgos encontrados y cerrados: guard runtime anti to-many fetch-join (la prohibición era solo
documental); `SortFieldMapIndexContractTest` asserta también `nullable: false` vía ClassMetadata;
serialización numérica canónica pineada (strings normalizados post-validación); verificación de
que el `SearchExceptionListener` legacy (priority 32) no intercepta `InvalidCursor` antes que
`ExceptionResponder` (16), pineada a PR3. El **`TraceEquivalenceStabilityTest`** es el test más
importante del sistema: mismo input ⇒ trace canónico byte-a-byte entre ejecuciones y refactors —
el drift en la *construcción* del trace era el único modo de corrupción silenciosa restante.

Riesgos residuales aceptados: disciplina humana del bump de `v` (runbook + review, no eliminable
técnicamente); semántica de affordance dependiente de review (K10); coordinación de ejecución de
PR3 (operativo, no arquitectónico).

## Secuencia ejecutada y freeze

PR1 (kernel puro: VOs + colaboradores + suites, sin contrato) → PR2 (motor + repositorios, wire
intacto) → PR3 (el único flip observable: envelope + PWA + Behat + observabilidad + válvula) →
PR4 (borrado del legado, puramente sustractivo; PR3 revertible sin tocar PR4). Los 29 escenarios
Behat se actualizaron dentro de PR3 — si Behat pasa en PR3, PR4 es solo resta.

**IMPLEMENTATION LOCKED (2026-06-10):** kernel único · trace como única fuente semántica del
cursor · SQL no normativo · envelope affordance-only · policies wire/batch como extensión
controlada. Sin nuevas decisiones estructurales sin reabrir el workflow. *(Overrides post-freeze
del ciclo D-1: ver nota de cabecera.)*

## Cursor confidentiality (K3 and K12 superseded)

**Context.** K3 signed the cursor and left its body readable: `values` is the boundary row's sort values and
its id, base64 of plain JSON. A cursor travels in a query string, so every list sorted by a personal column
published that column, one row a page, to every reader of a URL. Measured on `main` before this decision:

| List (repository) | Sortable fields | What a `next`/`prev` link carried in clear |
|---|---|---|
| Users register (`DoctrineUserSearchRepository`) | `email`, `status`, `createdAt`, `updatedAt` | the boundary user's **email** (sorted by `email`), always the user's id |
| Bank accounts, flat and per bank (`DoctrineBankAccountCollectionSearchRepository`, `DoctrineBankAccountSearchRepository`) | `holderName`, `createdAt`, `updatedAt` | the **holder name** (`#[PersonalData]`), always the account id |
| Banks (`DoctrineBankRepository`) | `name`, `shortName`, `createdAt`, `updatedAt` | bank name or short name, the bank id |
| Documents listing (`DoctrineDocumentListingRepository`) | `createdAt` | a timestamp, the document id |
| Audit timeline (`DbalAuditTimelineRepository`) | `occurredOn` | a timestamp, the `audit_log` row id |

Sinks the `after`/`before` value reached: browser history and anything a person pastes the URL into; the
per-error log line's `request_uri` and the framework's `Matched route` line whenever such a request errored
(a 422 `invalid-cursor`, any 5xx), and the API's and the PWA's Sentry request data, since no rule of
`RequestUriRedaction` or of its PWA mirror matched those two keys. Not reached: the Caddy access log (it
drops the query whole), `audit_log` (`AccessLogAuditListener` stores no URI) and the `keyset_search` /
`invalid_cursor` observability lines (cause and route only). A second inherited defect: the 512-character
cap applied on decode only, so a boundary value past roughly 215 characters minted a link the server then
refused with a 422.

- **C1 — The body is sealed with an AEAD.** `base64url(nonce ‖ XChaCha20-Poly1305-IETF(json{v, dir, values,
  fp}))`, a 192-bit random nonce per token, no separator and no separate signature: the tag is the integrity
  check. `v` becomes 2. A v1 token fails closed — its `.` is outside the alphabet (`payload`), and without it
  nothing opens (`signature`); it is never parsed as the old format. The four internal causes and the single
  indistinguishable 422 are unchanged; `signature` now means "does not open under this key". Fingerprint and
  direction stay inside the sealed body and are compared as before, so the fingerprint semantics do not move.
  The body is padded with trailing spaces to a multiple of 64 bytes before it is sealed, because an AEAD
  hides bytes and not length: unpadded, a token grows character for character with the sort value.
  Cost, measured: about 10 µs to mint and 13 µs to open a cursor against about 6 and 9 for the signed format,
  and a typical token of about 310 characters against 230. Discarded:
  - *Server-side cursor state* (the token is a random id, the position lives in a table or cache). Two
    writes for every page served, state every replica must share, an expiry that turns a slow reader's link
    into a 422, and a new store of personal values that needs its own erasure owner — to hide what one
    encryption call hides with no state at all.
  - *Carry the row id only and re-read its sort values on the follow-up.* One more read a page, the id still
    readable, and a cursor whose boundary row was deleted has no position left, which breaks the contract that
    a walk into a deleted gap recovers.
  - *Keep the signature and redact `after`/`before` in the sinks.* That lists sinks, and browser history,
    a pasted link and any third-party tool are not on the list. Kept only as C4.
  - *Deterministic (synthetic-IV) encryption*, so one position always yields one token. It reveals that two
    links share a position, and nothing needs the equality: the PWA follows links verbatim and keys nothing
    on them.
  - *The envelope/DEK keystore of `Shared/Crypto`.* It exists for persisted personal data with per-scope
    keys that are destroyed on erasure; a cursor is ephemeral, and a keystore read per page buys nothing.
- **C2 — The key is derived, never the raw secret.** HKDF-SHA256 of `kernel.secret` under the label
  `erpify.keyset-cursor.v2.xchacha20poly1305`, once per process (about 7 µs). The bytes that seal a cursor seal
  nothing else, and a format change is a label change. An empty secret is refused at construction (the signed
  format accepted one, and the test environment ran with one through a dotenv interpolation accident).
  Rotating `APP_SECRET` kills every live cursor: the next follow-up answers 422 `invalid-cursor` and the
  client restarts from the first page, which is what a deploy that bumps `v` already does. Discarded: a
  secret of its own in the environment, which adds a deploy-time value to protect and nothing a cursor needs,
  since no cursor has to outlive a rotation.
- **C3 — One length cap, on both sides: 2560 characters.** Sized from the widest position a sortable column
  can produce — a 255-character value at JSON's worst expansion (six bytes for a control character) is 1530
  bytes, the tie-break, column names, fingerprint and framing add under 200, nonce and tag 40, and base64url
  four characters for three bytes: 2358 measured with the padding of C1. Unicode and slashes are written unescaped to keep that
  bound. `encode()` enforces the cap too and throws `LengthException`, so a sortable column wider than the
  budget fails where the cursor is minted (a 500 naming the cause) instead of on the follow-up as a 422 the
  client cannot explain.
- **C4 — `after` and `before` are redacted in the request-URI vocabulary anyway.** `RequestUriRedaction::CURSOR_KEYS`
  and the PWA's `CURSOR_KEYS`, matched whole and held equal by `RedactionVocabularyParityTest`. With C1 this
  hides an opaque token, so it is redundant for confidentiality today. It stays because the token is still a
  bearer of a position in somebody's list, and because it is the control that would hold if a later format
  stopped being opaque.
- **Gate.** `KeysetCursorConfidentialityGateTest`: the codec's holders under `api/src` are exactly
  `KeysetPaginator` and `DoctrineSearchEngine`, and for every repository holding a keyset entry point and
  every field of its sort map, a boundary row with a sentinel in each ordering column yields a token holding
  neither sentinel in any reversible spelling and not readable as an encoded document. Restoring the signed
  format reds all six repositories. It proves nothing about a class that would build a token without the
  codec, and nothing about a value placed in a query string by anything other than a cursor.
