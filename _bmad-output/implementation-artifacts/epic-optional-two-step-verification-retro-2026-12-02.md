---
epic: optional-two-step-verification
date: 2026-12-02
verdict: rejected
criteria: declared
headless: true
owner_decision: pending owner
---

# Retrospectiva — Épica *optional-two-step-verification* (mitad MFA de DW-42)

## Resumen de la épica

- **Qué era.** Un segundo factor TOTP **opcional**, apagado por defecto para todos (ADMIN incluido), con códigos de recuperación, reseteo administrativo y por consola, alerta a los administradores de un administrador bloqueado y la superficie PWA. Mitad MFA de DW-42; la mitad DoS del lockout queda como riesgo aceptado (`SPEC.md` «Why», `docs/adr/two-step-verification.md` Context).
- **Modo.** *Stories mode* (carpeta de spec `_bmad-output/specs/spec-optional-two-step-verification/`), sin tablero `sprint-status`: no hay clave de retro que marcar ni `sprint_status.py` que correr. La completitud se comprobó contra `stories.yaml` (orden autoritativo) y el `status:` de cada `stories/<id>-*.md`.
- **Rango.** `fbcaf7f1^..30775f66` sobre `main` (19 commits en el rango, 7 de la épica — los seis squash más #1341, que solo escribe decisiones; `merge_count` 0). `git_evidence.py`: 594 ficheros tocados en el rango, incluidos los de PRs ajenas intercaladas.

| Historia | PR | Squash | Fecha merge | Ficheros · líneas |
|---|---|---|---|---|
| mfa-1 puerto, agregado sellado, enrolment (+ barrido de diferidos y un doc-12 retirado) | #1308 | `fbcaf7f1` | 2026-11-29 | 96 · +5477/−192 |
| mfa-2 segundo paso en toda ruta que acuña sesión | #1326 | `40451768` | 2026-11-30 | 155 · +6805/−326 |
| mfa-3 códigos de recuperación y desactivación | #1328 | `79f9a986` | 2026-11-30 | 82 · +4920/−302 |
| mfa-4 reseteo administrativo y comando de consola | #1329 | `7dbce2cd` | 2026-12-01 | 74 · +3297/−219 |
| mfa-5 alerta a administradores de un bloqueo privilegiado | #1335 | `0c0ea94f` | 2026-12-01 | 65 · +2914/−295 |
| mfa-6 PWA: segundo paso y panel de perfil | #1339 | `30775f66` | 2026-12-02 | 128 · +5316/−300 |
| decisiones sobre los límites de la alerta de mfa-5; **añade `mfa-7`** | #1341 | `b67cad15` | 2026-12-01 | (docs) |
| **mfa-7 cerrar cuatro límites abiertos de la alerta** | — | — | **sin empezar** | — |

- **Historias sin terminar (`pending_stories`): `mfa-7`.** `stories.yaml:96-110` la declara («Close the four open limits of the administrators' lockout alert»), añadida por #1341 (`b67cad15`, `git log -S'mfa-7'`), y no existe `stories/mfa-7-*.md`: para el planificador de `bmad-loop` eso es *pendiente*. Ninguna rama ni commit la nombra (`git log --all | grep mfa-7` → vacío). `PRODUCTION_SECURITY_CHECKLIST.md:3265-3296` deja los límites (1), (2), (6) y (7) «open until their story merges». **La épica no está terminada**, aunque las seis PRs que la delegación de esta retro enumeraba lo estén.
- **Inventario de evidencia.**
  - *Disponible:* `SPEC.md`, `stories.yaml`, `.memlog.md` (82 entradas), `integration-points.md`, los seis ficheros de historia con su registro de review; los seis squash en `main`; los commits de rama de cada PR (`gh api pulls/<n>/commits`); las 57 ejecuciones de `CI` sobre la rama `ccr-56684de5-aep33u` (`gh api actions/runs`); los check-runs de `main` en `30775f66`; el ADR y §7.
  - *Ausente:* **registros de sesión** (qué se intentó y se abandonó). El análisis de proceso se estrecha a los registros de review, el memlog y los mensajes de commit.
  - *Criterios:* los `success:` de CAP-1..CAP-9 de `SPEC.md` — `criteria: declared`.

## Hallazgos

Disposición: **arreglar** / **diferir** / **aceptar**. Toda fila lleva fuente.

### Reconciliación spec ↔ implementación

| # | Hallazgo | Fuente | Disposición |
|---|---|---|---|
| 1 | **La épica creció una séptima historia después de que su quinta se marcase `done`.** mfa-5 quedó `done` en `32a4fdc4` (15:58); una lectura posterior (`2c80b194`, 19:54, coautor *Claude Sonnet 5.5*, otra sesión y otro modelo) encontró siete límites que las tres capas de mfa-5 no habían visto, y el dueño decidió cerrar cuatro como `mfa-7` (memlog, última línea; #1341). Es la regla «un diferido de la épica es la última historia de la épica» funcionando — y es también la causa de que «seis PRs mergeadas» no signifique «épica cerrada». | `stories.yaml:96-110` · `2c80b194` · §7:3265 | **Diferir** a mfa-7 (A1). |
| 2 | CAP-2..CAP-9 tienen prueba nombrada en el árbol: `SecondStepKeyDerivationTest` (una sola verificación de contraseña, estructural), `SecondStepCredentialFlowsFunctionalTest`, `RecoveryCodeSpendLockFunctionalTest` (doble gasto con segunda conexión `NOWAIT`), `SecondFactorResetFunctionalTest`, `PrivilegedLockoutAlertFunctionalTest`, `CredentialRetiredDestroyReasonGateTest`, `CodeProofRulesGateTest`, `ErasureLockOrderTest`, `two_step_verification_enrolment.feature`, `pwa/tests/e2e/backoffice/second-factor-real-api.spec.ts`. | `find` en `HEAD`; matrices AC→test de cada historia | **Aceptar**. |
| 3 | CAP-7 cambió de forma por decisión: «una vez por identidad y día» aplica al bloqueo de inicio de sesión; el bloqueo del segundo paso conserva «una vez por bloqueo» (D-b). `SPEC.md` CAP-7 se re-derivó. | memlog D-b · ADR D9 | **Aceptar** (registrado). |
| 4 | Supuesto del asistente nunca contradicho y ya construido: reset de contraseña e invitación aceptada exigen el segundo paso como el canje del secreto (`SPEC.md` «Assumptions»). Vive en ADR D5 («on every path»). | `SPEC.md` · ADR D5 | **Aceptar**. |
| 5 | El ADR mide 173 líneas (objetivo del repo ≈150; tolerancia de cierre ≈170) y mfa-7 lo enmendará otra vez. Dos recortes previos (`mfa-3` fila 11: 161; `mfa-4` F11: 167; `mfa-5`: 171) muestran que cada historia lo empuja hacia arriba. | `wc -l docs/adr/two-step-verification.md` · registros de review | **Diferir** a mfa-7: recortar al enmendarlo (A2). |

### Delta de arquitectura y tamaño

| # | Hallazgo | Fuente | Disposición |
|---|---|---|---|
| 6 | **Dos épicas concurrentes empujaron el mismo agregado por encima de un umbral que ninguna cruzaba sola.** `User.php` pasó de 536 a 634 líneas; el merge de #1334 (ic-4, avatar, +29 en `User.php`) chocó con mfa-5 (`4494765a`, conflicto en `User.php`) y la salida fue suprimir `PHPMD.ExcessiveClassComplexity` con su razón (`a0cc77cc`). `User` lleva ahora cinco supresiones PHPMD (`User.php:63-67`). | `git show fbcaf7f1^:…User.php \| wc -l` · `4494765a` · `a0cc77cc` | **Aceptar** con la razón escrita; sin acción (no hay hallazgo que motive partirlo). Ver *Preguntas abiertas*. |
| 7 | `TotpFactor.php` nace en la épica y acaba en 470 líneas físicas con dos supresiones PHPMD (`TotpFactor.php:70-71`); mfa-3 la justificó (CI de `d8a4380f`), mfa-5 recortó docblocks para no añadir `ExcessiveClassLength` (fila CI-2, que registra 394 por la medida de PHPMD). `SecondFactorPanel.tsx`, 615 líneas en un solo componente. | `wc -l` · registros mfa-3 y mfa-5 | **Aceptar**; dato de proporción para mfa-7, que vuelve a tocar `TotpFactor`. |
| 8 | Tamaño por PR frente al objetivo ~70 ficheros (retro recovery-readiness, «Seguimiento»): 4 de 6 por encima (96, 155, 82, 128); mfa-2 lleva `warnings: ['oversized']` en su frontmatter. #1308 además mezcló mfa-1 con un barrido de diferidos (DW-71/77/78, `access_control`, gate táctil) y un doc-12 construido y luego retirado (`321abc0e`). | tabla del resumen · `prnew` de #1308 | **Aceptar** mfa-2 (el contrato «toda ruta que acuña» no se parte sin dejar una ruta abierta); lección en el hallazgo 13. |

### Lentes de código: qué vio cada control

Esta retro **no volvió a invocar `bmad-review`** sobre el diff (ejecución headless; las seis historias ya pasaron las tres capas con triaje registrado). Se reutilizan esos registros; **el diff completo no se re-revisó en esta sesión**.

| Historia | Capas (dónde) | Rondas de CI con fallo antes del verde |
|---|---|---|
| mfa-1 | tres capas, sesión coordinadora, 2026-11-28 (21 filas + 4 decisiones del dueño) | 5 (`24e51fbd`, `95681c8b`, `baffced5`, `8c6c6ab5`, `82473da7`; las dos últimas son de doc-12) |
| mfa-2 | tres capas en paralelo, 2026-11-29 (O1–O3, P1–P17) | 3 (`9d3b1c5b`, `d2160976`, `e9bd1b3d`) + Sonar 62,5 % de cobertura nueva |
| mfa-3 | tres capas, sesión del director, 2026-11-30 (11 filas) | 1 (`d8a4380f`) + una ronda cancelada antes de terminar |
| mfa-4 | tres capas sobre `80b0a2a0`, 2026-11-30 (B-MAJOR + 20 filas) | 1 (`80b0a2a0`) + la ronda de lint 2 sobre `440113a4` (fila CI-6; su ejecución figura `cancelled`) |
| mfa-5 | tres capas, 2026-12-01 (D-a..D-h + 20 filas) **y una cuarta lectura posterior** (`2c80b194`) | 2 (`7eb0d605`, `32752780`) |
| mfa-6 | tres capas sobre `87ccb86f`, 2026-12-01 (15 filas) | **0** |

**Lo que solo vieron las capas** (diseño o carrera; ningún test existente podía fallar):

- mfa-2 P1: la confirmación gastaba el cubo del inicio de sesión, así que una sesión robada podía dejar en 429 el siguiente login del dueño. P2: un factor activado después de que la puerta decidiese «no requerido» seguía acuñando sesión.
- mfa-3 #1: la generación de códigos descartaba el veredicto de su prueba (un factor pendiente al probar y confirmado antes de emitir recibía códigos sin código). #2: la desactivación borraba los avisos que su fila aún debía.
- mfa-4 B-MAJOR: resetear un factor **bloqueado** entregaba la cuenta a quien tiene la contraseña, en silencio → confirmación explícita y 409 (decisión del dueño).
- mfa-5 D-g/D-h: un reset perdía la alerta de bloqueo debida; un bloqueo disparado en vuelo o en el mismo segundo quedaba descargado.
- mfa-6 #2 y #6: un código gastado se reenviaba; la recarga por credencial sustituida destruía los códigos de recuperación en pantalla.

**Lo que solo vio CI** (las capas leen; CI ejecuta):

- mfa-2 CI 2 (`e9bd1b3d`): **un parche de la propia review (P7) introdujo una regresión** — una identidad suspendida sin factor recibía 401 de código rechazado en vez del 403 de la acuñación; la cazó `LoginRacingASuspensionFunctionalTest`.
- mfa-1 (`723a1200`): el test funcional leía fuera del sobre `data`; `ConfirmationGuardAdjacencyGateTest` confundía `->confirm(` del caso de uso con una confirmación de consola; faltaba el caso de paginado de `DbalTotpFactorPersonReferences`.
- mfa-5 CI-4/CI-6: tres correos al dueño por un solo levantamiento; una fila de auditoría imposible de escribir dentro de la transacción del test.
- mfa-2 Sonar: cobertura de código nuevo 62,5 %, que obligó a tests con `CoversClass` sobre una docena de ficheros.

**Y una vez ninguno de los dos:** los siete límites de mfa-5 (hallazgo 1) los encontró una lectura posterior al `done`, de otro modelo, con CI verde y las tres capas aplicadas.

### Proceso

| # | Hallazgo | Fuente | Disposición |
|---|---|---|---|
| 9 | **Las rondas de lint en CI son el coste dominante de un entorno sin PHP.** El contenedor remoto tiene PHP 8.3 (el proyecto exige `^8.5`, `api/composer.json:15`), sin `api/vendor` y sin demonio Docker (verificado en esta sesión: `php -v`, `docker info` → «Cannot connect»). Las cinco historias PHP dicen en *Verification* «Not run locally … CI judges the rest» y suman 12 ejecuciones de CI fallidas en la rama (10 de mfa-1..5, 2 del doc-12 retirado) más una ronda cancelada a medio fallo; mfa-6, la única con su cadena (Node) en local, pasó lint, grafo, formato, tipos y 2869 tests unitarios antes de empujar y **no tuvo ningún fallo**. Firma de arreglar a ciegas: `5093e7b6` («apply Rector's tearDown shape») seguido de `2791553a` («restore the tearDown's statement spacing»), Rector y php-cs-fixer tirando en direcciones opuestas sin poder correr ninguno. | *Verification* de mfa-1..5 y mfa-6 · `gh api actions/runs?branch=ccr-56684de5-aep33u` · `5093e7b6`/`2791553a` | **Arreglar (proceso)** — A3. |
| 10 | **Una rama de vida larga para seis PRs.** Las seis PRs salen de `ccr-56684de5-aep33u` (head ref de cada una); tras cada squash la rama recibe `main` por merge en vez de rehacerse, así que `pulls/1339/commits` lista 97 commits, 87 ya en `main` por squashes anteriores, 24 de ellos merges (de `main` y de las ramas de los subagentes). Cuatro de esos merges tuvieron conflicto: `.memlog.md` + `docs/architecture-api.md` (`6676b95f`), `docs/architecture-pwa.md` (`2333af56`), `User.php` contra ic-4 (`4494765a`) e `IdentityMaintenanceSchedule.php` contra #1337 (`1b7b04bb`). El `CLAUDE.md` raíz pide ramas cortas y rebase; el nombre `ccr-…` lo impone la herramienta en la nube (handoff `ccr-e564c165-uwnev5`, «BRANCH»). | `gh api pulls/<n>` · `git log --merges` | **Arreglar (proceso)** — A5. |
| 11 | **Delegación del dueño: bien registrada en cada decisión, no registrada como concesión.** El memlog distingue 24 «decision by user», 7 «decision by director» (3 etiquetadas «under the owner's delegation», 2 que lo dicen en el texto y 2 sin mención, de 2026-11-28 y de mfa-5) y 1 «decision by assistant» que el dueño confirmó después. §7 y ADR D9 firman «director under the owner's delegation, 2026-12-01», y una review cazó una atribución errónea al dueño (mfa-5 F11). Pero **ninguna línea `(direction)` registra cuándo y con qué alcance delegó el dueño**: la primera mención es una decisión ya tomada (mfa-5, 2026-12-01). Lo que el dueño se reservó sí fue suyo: los límites de mfa-5 los decidió Sergio (memlog, última línea; §7:3283). | `grep -c` sobre `.memlog.md` · §7 · mfa-5 F11 | **Arreglar (proceso)** — A6. |
| 12 | **Disparador de la A3 de recovery-readiness alcanzado.** Aquella retro decidió no escribir la regla sobre copy que nombra un paso inalcanzable hasta «una segunda instancia». mfa-2 P3 lo es: el aviso de bloqueo decía al dueño «cambia la contraseña», paso que el propio segundo paso bloqueado rechaza; lo cazó una capa, no un AC. (mfa-4 E2 es vecino: el correo prometía un inicio de sesión solo con contraseña.) | mfa-2 *Review Triage Log* P3 · mfa-4 E2 · retro recovery-readiness A3 | **Arreglar** — A4 (la redacción y el sitio ya están decididos). |
| 13 | **Trabajo duplicado en la PR de mfa-1.** #1308 construyó, revisó y arregló en CI un doc-12 completo (`4b4c5b52`, `794a1db0`, `c73d72de`, `82473da7`, `80487970`) y lo retiró (`321abc0e`, «withdraw this branch's doc-12 in favour of the one merged in #1309»). Al día siguiente #1310 (`b98be1d2`) añadió `scripts/story-claim-check.sh` y la regla «Claim a story before working it». | `prnew` de #1308 · `b98be1d2` | **Aceptar** — el guardarraíl ya existe; se deja la cifra. |
| 14 | **Las seis PRs no tuvieron revisor humano ni bot de seguridad**: cero comentarios en línea y un único comentario por PR, de `sonarqubecloud[bot]`. El control fue el trío de capas (mismo modelo que el autor en la sesión del director) más las decisiones del dueño. El hallazgo 1 es la medida de lo que eso deja pasar: una lectura de otro modelo encontró siete límites tras el `done`. | `gh api pulls/<n>/comments`, `issues/<n>/comments` | **Aceptar**; ver *Preguntas abiertas* 2. |
| 15 | **Residuales en §7.** 19 entradas de la épica (`PRODUCTION_SECURITY_CHECKLIST.md:3219-3395`): 6 cerradas (`[x]`) y 13 abiertas como riesgo vigilado, entre ellas el bloqueo del segundo paso disparable por quien tenga contraseña, enlace de reset o secreto de recuperación (3233), el reset por un administrador sin factor propio (3304, aceptado por el dueño 2026-11-30), el portapapeles y el campo sin máscara (3320, 3328, director 2026-12-01) y los cuatro límites que cierra mfa-7 (3265). Ninguno se duplica aquí ni en una issue. | §7 | **Aceptar**. |

## Verificación de comportamiento

**No se ejercitó el sistema en esta sesión** (sin demonio Docker; PHP 8.3). Lo que sustituye: CI de `main` en `30775f66` con `API Behat`, `API Tests (PHPUnit)`, `API Lint (PHP quality)`, `PWA (Node)`, `PWA (E2E)` en sus dos shards, `SonarCloud` y `Static` en `success` (`PWA Burn-In` `skipped`, es semanal). `second-factor-real-api.spec.ts` existe y el target e2e recorre `pwa/tests/e2e`; **que se ejecutó se infiere de eso, no de haber leído un informe**. La propia mfa-6 dejó el e2e «written, not run» en local. Los presupuestos de consultas Behat de mfa-4 se subieron «by reasoning, not by measurement» (mfa-4 *Verification*); el verde posterior de `API Behat` los mide.

## Seguimiento de la retro anterior

La anterior por fecha es `epic-recovery-readiness-retro-2026-12-01.md`. A1 **hecho** (#1340), A2 **cerrado** sin cambio de herramienta, A3 **cerrado: contar** — y su disparador se alcanzó (hallazgo 12 → A4). `sprint-status.yaml` no tiene `action_items` abiertos de épicas anteriores; *stories mode* no lo escribe, así que **no se propone ni se escribe ninguna transición**.

## Action items

Propuestos, no aplicados.

| ID | Acción | Dueño | Estado |
|---|---|---|---|
| **A1** | Construir `mfa-7`: según `stories.yaml:106-110`, (2) y (6) se diseñan juntos y **la forma de persistencia (tabla de obligaciones, su dueño de borrado, su clasificación person-reference) se presenta al dueño antes de escribir código**; tests primero; tres capas (superficie GDPR y auditoría). Es lo único que impide cerrar la épica. | Sergio (forma de persistencia) · dev loop | abierto |
| **A2** | Al mergear mfa-7, retirar la carpeta de spec entera (precomprobación hecha aquí, sección siguiente): cerrar DW-42 en `deferred-work.md` con `resolution:` que nombre #1308..#1339 y la PR de mfa-7, re-apuntando su mención de la carpeta (`deferred-work.md:357`) al ADR; borrar el handoff `_bmad-output/handoffs/ccr-e564c165-uwnev5/` (sus pendientes DW-72/DW-74 ya constan en las `resolution:` de esas entradas); recortar el ADR a ≤170 líneas al enmendarlo. | quien cierre mfa-7 | **hecho** 2026-12-02 tras #1345 (DW-42 cerrada, carpeta y handoff retirados, ADR recortado) |
| **A3** | **Propuesta de automatización (guardarraíl de entorno).** Señal: «cada vez que algo se rompe → guardarraíl» y repetición ≥5 historias (hallazgo 9). Lo más ligero que encaja es el **script de setup del entorno en la nube** (herramientas de entorno, no un hook): instalar PHP 8.5 y `composer install` en `api/` para que `vendor/bin/phpstan`, `rector --dry-run`, `php-cs-fixer --dry-run`, `phpmd` y `phpcs` corran sobre los ficheros cambiados sin Docker. Coste sin medir: que PHP 8.5 esté disponible por paquete en la imagen y que el install no exija extensiones ausentes; PHPUnit funcional y Behat seguirán necesitando la base de datos (CI). *Alternativa descartada:* un comando `/ci-lint-roundtrip` que lea los logs del job fallido — la nota del handoff dice que el proxy bloquea el host de blobs de logs, y solo acorta un ciclo que el guardarraíl elimina. | Sergio decide; lo instala quien él indique | **aceptado 2026-12-02** — host `ppa.launchpadcontent.net` permitido en el entorno `erpify`; PHP 8.5 + `vendor/` medidos en sesión; script de setup pendiente de guardar |
| **A4** | **Regla (error → regla).** La segunda instancia que fijaba la A3 de recovery-readiness ya existe (hallazgo 12). Escribir en la sección «Code review» del `CLAUDE.md` raíz la frase ya decidida: copy que nombra un paso lista dónde se alcanza y un test fija el destino. | Sergio confirma; una línea | **hecho** en esta PR — `CLAUDE.md` «Code review» |
| **A5** | **Flujo (repetición → workflow).** Una rama fresca desde `origin/main` por historia (`make worktree.create BASE=origin/main`) en lugar de reutilizar la rama `ccr-…` tras cada squash. Si la herramienta en la nube impone el nombre, al menos `git reset --hard origin/main` de esa rama tras cada merge. Mide: 24 merges, 4 conflictos, listas de commits acumuladas. | Sergio decide | **aceptado 2026-12-02** — la rama `ccr-…` se rehace desde `origin/main` tras cada squash |
| **A6** | **Regla de registro.** Cuando el dueño delega, una línea `(direction)` en el memlog con fecha y alcance («decidid vosotros X; me reservo Y»), y una sola etiqueta: `decision by director under the owner's delegation`. Lo reservado sigue siendo `decision by user`. | Sergio confirma | **hecho** en esta PR — `CLAUDE.md` «bmad working artifacts» y línea `(direction)` en el memlog |
| **A7** | **Guardarraíl de cierre.** `make bmad.status.audit` no lee carpetas de spec (`CLAUDE.md` raíz, «bmad working artifacts»), y esta épica pareció cerrada con un id sin artefacto. Extender la auditoría para listar, por carpeta, los ids de `stories.yaml` sin `stories/<id>-*.md` en `done`. Barato y offline. | Sergio decide | **hecho** en esta PR — check C de `scripts/bmad-status-audit.sh`; en su primera ejecución también señaló `spec-documents-context` (doc-1 sin story file, doc-11 pendiente) |

## Cierre de la carpeta de spec: bloqueado

`CLAUDE.md` raíz, «bmad working artifacts»: la carpeta se cierra «when every id has a `done` story file and the PRs carrying them are merged», y se borra entera, nunca una historia o un compañero suelto. `mfa-7` no tiene fichero de historia, así que **la carpeta no se borra en esta PR**; borrarla eliminaría el contrato que `bmad-loop run --spec` despacharía. Lo que ya se comprobó para que A2 sea solo un borrado:

- **`@accepted-risk`**: ningún tag en la carpeta (`grep -rn` → vacío).
- **Enlaces Markdown hacia la carpeta** desde ficheros que se quedan: ninguno. **Menciones en prosa**: `deferred-work.md:357` (DW-42) y el handoff `ccr-e564c165-uwnev5/general/20261122-212555-…md` (que se borra). Nada en `CLAUDE.md`, `api/CLAUDE.md`, `pwa/CLAUDE.md`, `docs/`, el código ni §7.
- **Destilado**: cada decisión del memlog tiene casa durable — D1–D9 del ADR (puerto, agregado, clases de prueba, alcance aleatorio, segundo paso y bloqueo, recuperación y reset, códigos, desactivación, alerta), §7 (residuales y su aceptación fechada), `docs/architecture-pwa.md` («Second factor (TOTP)»: `PasswordProof`, `OneTimeCodeInput`, sin QR, retención de recarga, 429 propio, vaciado del código) y `docs/api-error-contract.md` (tipos nuevos). Los hechos de `integration-points.md` que el ADR no repite (`setToken(null)` al retener una acuñación) viven en el código que los aplica (`SecondStepLoginGate.php:73`, `RedeemRecoverySecretController.php:115`). **Pendiente de mfa-7**: su contrato vive hoy solo en `stories.yaml:96-110` y §7:3265; al cerrarla, lo que decida debe entrar en el ADR antes del borrado.

## Veredicto de aceptación

**Máquina: rejected** · criterios **declarados** (`SPEC.md` CAP-1..CAP-9). **Decisión del dueño: pendiente.**

- La regla del skill es dura: con `pending_stories = [mfa-7]` el veredicto de máquina es *rejected*, no *accepted-with-open-items*. No es un juicio sobre lo entregado: CAP-1..CAP-6, CAP-8 y CAP-9 están sostenidos por las pruebas del hallazgo 2 y el CI verde de `30775f66`.
- **CAP-7** está entregado en su forma decidida (D9, D-b) con cuatro límites que el dueño eligió cerrar (§7:3265): ese es el contenido de mfa-7.
- Si el dueño quiere un veredicto distinto para la parte entregada (p. ej. *accepted-with-open-items* con mfa-7 como único abierto), lo escribe en `owner_decision` del frontmatter y aquí; esta retro no lo presume.

## Preguntas abiertas

1. `User.php` (634 líneas, cinco supresiones PHPMD) lo crecen dos épicas a la vez; ningún hallazgo de esta motiva partirlo, pero mfa-7 lo volverá a tocar si (7) cambia los instantes de `privileged_lockout_*`.
2. ¿Una lectura de otro modelo antes del `done` de una historia de seguridad, como la que halló los siete límites (hallazgo 14)? Hoy el `CLAUDE.md` raíz la recomienda sin exigirla; esta épica da un caso medido a favor.
3. Esta retro no ejercitó el flujo en un stack real ni consultó a Codex/Winston como la de recovery-readiness; si el dueño lo quiere, el hueco es *Verificación de comportamiento*.

## Supuestos (ejecución headless)

- **Épica** tomada de la invocación (carpeta nombrada) → *stories mode*; sin `detect-epic`, porque no hay tablero ni clave entera. `pending_stories` = `[mfa-7]`, calculado a mano contra `stories.yaml` y `stories/`.
- **Veredicto de máquina *rejected*** forzado por esa historia pendiente, sin decisión humana.
- **Ubicación y lengua del documento:** el skill pide `{spec-folder}/RETROSPECTIVE.md` en inglés; se siguió el precedente de #1338 (`{implementation_artifacts}/epic-<slug>-retro-<fecha>.md`, en español como todas las retros del directorio) porque la carpeta de spec está destinada a borrarse y la retro debe sobrevivirla.
- **Sin escritura en `sprint-status`**: épica de carpeta, sin tablero propio.
- **Cada action item es una propuesta**; ninguno se aplicó.
