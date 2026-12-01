---
epic: recovery-readiness
date: 2026-12-01
verdict: accepted-with-open-items
criteria: declared
headless: false
---

# Retrospectiva — Épica *recovery-readiness* (mitad de producto de #602)

## Resumen de la épica

- **Qué era.** Que todo administrador tenga un secreto de recuperación vivo y que cada superficie que dice al usuario qué hacer ponga *expulsar las otras sesiones* antes de *cambiar la contraseña*. Mandato previo al primer cliente, registrado en `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- **Modo.** Mixto, y por eso `detect-epic` no corrió: la clave de épica es un slug y `sprint_status.py` solo acepta `--epic <entero>` (`{"ok": false, "error": "argument error: argument --epic: invalid int value: 'recovery-readiness'"}`). La comprobación de historias sin terminar se hizo a mano contra git y contra el `status:` de los ficheros de historia (más abajo).
- **Rango.** `043c236c^..2a84ac7d` (21 commits en el rango; 5 son de la épica, el resto es trabajo ajeno intercalado en `main`). `merge_count` 0: squash por PR.

| Historia | PR | Commit | Alcance | Ficheros · líneas |
|---|---|---|---|---|
| plan + spec RR-1 | #1069 | `043c236c` | solo docs: story RR-1, story RR-2, spec RR-1, tablero | 4 · +267 |
| RR-1 aviso a todo administrador sin secreto vivo | #1073 | `d0ed6229` | `live` en `GET /me/recovery-secret` (regla en `RecoverySecret::isLiveAt`), `RecoveryReadinessProvider`, `NoticeBanner`, `globalSetup` e2e | 47 · +1911/−468 |
| RR-2 expulsar primero, rotar después | #1087 | `0b9d0dd6` | mail de contraseña cambiada, pista en `ChangePasswordForm`, toast + aviso de una vez tras el canje, enlace a `/recovery` en el login, §7 | 19 · +580/−11 |
| RR-3 prueba de navegador del aviso post-canje | #1093 | `2dcd4192` | spec Playwright con identidad dedicada, siembra en `make pwa.test.e2e`, sin código de producción | 6 · +406/−11 |
| cierre de la carpeta de spec | #1094 | `2a84ac7d` | borra `_bmad-output/specs/spec-recovery-readiness/` y apunta el tablero congelado | 8 · +3/−515 |

- **Historias sin terminar.** El tablero congelado lee `rr-2-evict-first-guidance: backlog` y `epic-recovery-readiness: in-progress` *por diseño* (cabecera del fichero, líneas 8-13: «will read in-progress/backlog for ever»). Contra la evidencia que sí mide la entrega: los tres PRs están mergeados (`gh pr view`: #1073 2026-10-22, #1087 2026-10-22, #1093 2026-10-23, todos con checks no verdes = ninguno) y los ficheros de historia recuperados de git (`2a84ac7d^`) llevan `status: done` (RR-2, RR-3) y `status: 'done'` el spec de RR-1. **`pending_stories` efectivo: vacío.** Esta es la única comprobación de completitud que hubo; no vino del script.
- **Inventario de evidencia.**
  - *Disponible:* `SPEC.md`, `stories.yaml`, `.memlog.md` y los dos ficheros de historia, **leídos de git** porque la carpeta se borró en #1094 (`git show 2a84ac7d^:_bmad-output/specs/spec-recovery-readiness/…`); `spec-rr-1-…md` y `rr-1-…md` (aún en el árbol; las citas `spec-rr-1-…md:N` de este documento son de `git show d0ed6229:_bmad-output/implementation-artifacts/spec-rr-1-recovery-secret-readiness-warning.md`, para que sigan resolviendo cuando A1 lo retire); `git_evidence.py` sobre el rango; el tablero congelado; CI de `main`; los comentarios de PR.
  - *Ausente:* **registros de sesión** (qué se intentó y se abandonó durante `bmad-loop run`). Lo único que sobrevive son notas de memoria de sesión sobre el run, que no son fuente primaria. **El análisis de lecciones de proceso se estrecha a lo que dejan los `Review Triage Log` y el `.memlog.md`.**
  - *Sin declarar como criterios propios de la épica:* no hubo documento de épica aparte; los criterios declarados son los `success:` de CAP-1..3 de `SPEC.md` y los AC de cada historia. `criteria: declared`.

## Hallazgos

Disposición: **arreglar** / **diferir** / **aceptar**. Toda fila lleva fuente.

### Reconciliación spec ↔ implementación

| # | Hallazgo | Fuente | Disposición |
|---|---|---|---|
| 1 | El bloque congelado de RR-1 dice «`NoticeBanner` … no importa `context/`»; el componente importa `safeHref` de `context/shared`. La regla citada (`pwa/.dependency-cruiser.cjs`, `erpify-not-bounded-context`) lo admite explícitamente (`pathNot: "^src/context/shared/"`). Decisión del dueño registrada y sin objeción. | `spec-rr-1-…md:106` · `pwa/src/components/erpify/NoticeBanner.tsx:3` (en `d0ed6229`) | **Aceptar** — se registra aquí para que una retro futura no lo vuelva a marcar. |
| 2 | `SPEC.md` fijaba «No behaviour change: CAP-2 is copy plus one documentation correction». Lo construido añade un módulo con estado (`recoveryRedeemedNotice.ts`), un componente cliente (`RecoveryRedeemedNextStep.tsx`), un enlace «Use a recovery secret» en `LoginForm` y un cambio en `AccessWall`. No cambia redención, reseteo ni cambio de contraseña (que era la restricción real), pero «solo copy» describía mal el diff. | `SPEC.md` (`2a84ac7d^`) · `git show 0b9d0dd6 --stat` | **Aceptar** — la restricción sustantiva se cumplió; la etiqueta era imprecisa. Lección en el hallazgo 7. |
| 3 | AC4 de RR-2 pedía reescribir una cláusula de §7 que #1001 ya había reescrito; la historia lo detectó y lo cumplió dejando §7 exacto. | story RR-2 `Design Notes` («AC4») | **Aceptar** (resuelto dentro de la historia). |
| 4 | RR-3 prometía «Cambiar código de producción: nunca». Verificado: los 6 ficheros del commit son la historia, `make/pwa.mk`, tres de `pwa/tests/e2e/` y `constants.ts`. | `git show 2dcd4192 --stat` | **Aceptar** — contrato cumplido. |

### Delta de arquitectura y duplicación

| # | Hallazgo | Fuente | Disposición |
|---|---|---|---|
| 5 | No se recalculó el grafo antes/después. Lo que hay es la puerta `make pwa.lint.graph` dentro de `pwa.quality` (que CI ejecuta) y los checks de los cinco PRs sin ningún no-verde. **Vista estrechada: «sin arista prohibida» descansa en la puerta, no en un diff de grafos propio.** El patrón nuevo (`RecoveryReadinessProvider` en `context/shared/access/infrastructure/ui/` + hook en `application/`) está calcado de `AuthProvider`/`useSession` a propósito. | `spec-rr-1-…md:55,72,112` | **Aceptar**. |
| 6 | Duplicación aceptada y medida: la ruta de *Active sessions* está escrita dos veces (`ChangePasswordForm.tsx:28`, verificado en `origin/main`, y `backofficeMenu.ts:301` según el triaje; esa segunda no se re-abrió), y el copy del aviso/panel de RR-1 se repite. Ambas rechazadas en review con razón (unificar añade superficie pública a `Routes`; el copy lo fijó UX). | story RR-2 pase 2, fila 1 · `spec-rr-1-…md` fila 11 | **Aceptar**. |
| 7 | **Crecimiento de tamaño.** `BackOfficeLayoutClient.tsx` pasó de 773 a 838 líneas con RR-1 (+65 netos; los 414/349 de churn son reindentación de Prettier por envolver en el proveedor, fila 11 de RR-1) y está hoy en 810. No es de la épica, pero es el fichero más grande que tocó. | `git show <sha>:… \| wc -l` en `043c236c`/`d0ed6229`/`origin/main` · `git_evidence.py` | **Aceptar / no enrutado.** Deuda vista de pasada; sin acción propuesta (ver *Preguntas abiertas*). |

### Lentes de código (resultado de los review de las propias historias)

Esta retro **no volvió a invocar `bmad-review`** sobre el diff: las tres historias ya pasaron cuatro capas cada una, con triaje registrado. Se reutilizan esos registros como evidencia en lugar de repetirlos; **el diff completo no se re-revisó en esta sesión**.

| Historia | Capas y dónde corrieron | Resultado |
|---|---|---|
| RR-1 | Blind, Edge, Verification Gap y Acceptance Auditor, en paralelo y solo lectura, en la sesión de implementación (`spec-rr-1-…md:105,116`) | 22 filas; 6 `medium` (filas 1, 2, 8, 16, 17 y 18) aplicados |
| RR-2 | dos pasadas dentro de `bmad-loop` (23 + 24 hallazgos) y `bmad-code-review` de 4 capas sobre #1087 | 0 high; todos los `patch` aplicados |
| RR-3 | una pasada de 4 capas (23 hallazgos) | 0 high/medium; 4 grupos de `low` aplicados |

**Lo que esos reviews encontraron y ninguna historia habría visto sola** (fuente: los tres `Review Triage Log`):

- **RR-1, medium (cuatro capas coincidieron):** `page.locator("aside")` en `app-shell`, `sidebar` y `banks` (6 sitios) choca en modo estricto con la banda mientras el spec de RR-1 deja al admin compartido sin secreto. Es un efecto de una historia sobre specs de otras; se acotó con `data-testid="bo-layout__sidebar"`.
- **RR-1, medium:** los reintentos de CI (`retries: 2`) volvían a gastar revoke+mint y superaban el límite de 10 pruebas de contraseña / 15 min; se salta también con `testInfo.retry > 0`.
- **RR-2, medium ×2:** el aviso decía «use Forgot password» pero solo enlazaba al perfil, donde cambiar contraseña exige la actual; y el mail mandaba a «use your recovery secret … from the sign-in page» cuando el login **no enlazaba `/recovery`** (solo salía en el muro LOCKED). Ambos arreglados (`Routes.FORGOT_PASSWORD`, `login-form__recovery-link`).
- **RR-2, `deferred:` con premisa falsa:** el diferido decía que `pwa/tests/e2e` no tenía recuperación; sí la tenía (`fixtures/recovery-secret-api.ts`). Corregido en la code review de #1087.
- **RR-3, falsación medida:** navegación dura en lugar de `router.push` → rojo; `clearRecoveryRedeemed()` comentado → rojo en `toHaveCount`; ambos restaurados copiando bytes.

### Acuerdos de proceso verificados contra el árbol

| # | Hallazgo | Fuente | Disposición |
|---|---|---|---|
| 8 | **Regla «un diferido de la épica es una historia de la épica» (retro images, #6) se cumplió a la letra.** El test de navegador que la review de RR-2 aplazó pasó a ser la historia `rr-3` al final de la épica; no hay ninguna entrada de recovery-readiness en `deferred-work.md` (`grep -nE "recovery-readiness\|RR-[123]" deferred-work.md` → vacío). | `.memlog.md` («per the epic rule it becomes the epic's last story rr-3») | **Aceptar** — es lo que la regla pide. |
| 9 | **Deuda de las tres capas por historia:** RR-1, RR-2 y RR-3 la tienen pagada y el artefacto de cada una dice dónde corrió. | tabla anterior | **Aceptar**. |
| 10 | **Lección sobre contratos de copy.** Los dos `medium` de RR-2 son del mismo tipo: la copy nombra un paso («Forgot password», «sign-in page → recovery secret») y nadie había comprobado que el paso fuese alcanzable desde donde se pinta. Lo cazó la capa Edge, no el AC. Una historia etiquetada «solo copy» (hallazgo 2) es justo donde nadie piensa en alcanzabilidad. | triaje RR-2 pase 1, filas 3 y 6 | **Arreglar (proceso)** — ver acción A3. |
| 11 | **Id `DW-70` ambiguo.** El `.memlog.md` y el triaje de RR-2 llaman «DW-70» al diferido del test de navegador (entrada local de `bmad-loop`, retirada antes de mergear). `deferred-work.md:583` usa hoy `DW-70` para otra cosa (huella del cursor de auditoría, creada en #1118). En `main` nunca existió un `DW-70` de recovery-readiness (`git log -S'DW-70'` solo da #1118 y #1134). Como esos ficheros ya no existen, nadie puede confundirlos hoy. | `deferred-work.md:583` · story RR-2 triaje, última fila | **Aceptar** — sin consumidor vivo; se deja dicho. |
| 12 | **Residuales de producto, ya con dueño.** Un canje cuya sonda de sesión falla no recibe toast ni aviso; el aviso vive en memoria de pestaña y se pierde con recarga o con una sonda que falla mientras se muestra; un administrador cuyo secreto caducó solo recibe el banner (alcance remoto: `RecoverySecret::RECOVERY_SECRET_TTL = 'P10Y'`, `api/src/Iam/Identity/Domain/Entity/RecoverySecret.php:73`; la épica gastó en esa variante la rama «revoca si caducado» del `globalSetup`, copy propio y un escenario Behat — es un dato de proporción, no un defecto). Están en §7 y **aceptados por Sergio el 2026-11-05 al cerrar #602** (`PRODUCTION_SECURITY_CHECKLIST.md:1514-1530` y siguientes). | §7 | **Aceptar** — registro existente; no se duplica aquí ni en una issue. |
| 13 | **Residuales de la prueba de navegador.** La organización e2e tiene un segundo ADMIN; el burn-in `--repeat-each=10` solo ejecuta la repetición 0 de los dos specs (presupuesto de 10 pruebas de contraseña / 15 min por identidad); la siembra no repara una identidad dedicada ya bloqueada o con otra contraseña (rechazado en review: ningún spec la produce). CI de `main` en `263c7655` verde con los dos shards de `PWA (E2E)` en `success`; `PWA Burn-In` figura `skipped` (es semanal). | story RR-3 *Riesgos residuales* · `gh run view 46719284094` | **Aceptar**. |

## Superficie reescrita después de la épica

**#1204 (`30059367`, 2026-11-05, «close #602») reescribió lo que la épica entregó, y la primera versión de esta retro no lo nombraba.** Verificado en el árbol:

- La variante «none» de la banda de RR-1 ya no es una banda: `BackOfficeLayoutClient.tsx:789-795` envuelve el contenido en `RecoveryEnrolmentGate`, un muro para un ADMIN sin secreto vivo. La banda queda para `expired` y para una sesión abierta por canje.
- `recovery-readiness-real-api.spec.ts` —el que esta retro citaba como prueba de CAP-1— hoy se titula «Recovery enrolment wall» y afirma `banner(page)` con `toHaveCount(0)` (líneas 84 y 111), no la banda. #1204 también reescribió `recovery-redeemed-notice-real-api.spec.ts` y `global-setup.ts`, y borró el e2e que probaba que el foco llega a la banda (`expectNoticeFirstWhereFocusLands`): hoy solo lo prueba el unitario `backOfficeLayoutRecoveryNotice.test.tsx`.
- **Consecuencia para la evidencia de CAP-1:** se ancla a #1073 (`d0ed6229`), no al comportamiento actual de `main`. Al cierre de la épica el e2e de RR-1 cubría solo «sin secreto → acuña» (`2dcd4192:pwa/tests/e2e/backoffice/recovery-readiness-real-api.spec.ts`); Behat cubre solo el GET (tres escenarios: none, live, expired; `recovery_secret_read.feature`); «no-admin» y «lectura pendiente» son solo unitarios; y «la banda reaparece tras un canje» no lo afirmaba ningún e2e —el spec de RR-3 no contenía `complementary «Account recovery»`—; la aserción que hoy lo cubre (`recovery-redeemed-notice-real-api.spec.ts:159`) la añadió #1204.
- `RecoveryRedeemForm.tsx:125-126` llama seguidas a `markRecoveryRedeemed()` (RR-2) y `markSessionRedeemed()` (#1204): dos marcas en memoria de módulo para el mismo hecho, «acabo de canjear», con ciclos de vida distintos (una se consume una vez, la otra dura la sesión). Es un diseño posterior a la épica; se plantea en *Preguntas abiertas*, no se arregla aquí.

## Verificación de comportamiento

**No se ejercitó el sistema en esta sesión.** No se levantó el stack ni se corrió Playwright. Lo que sustituye, y su límite:

- CI de `main` en `263c7655` (`46719284094`): `PWA (E2E) [shard 1/2]` y `[shard 2/2]`, `API Behat`, `API Tests (PHPUnit)`, `API Lint`, `PWA (Node)` y `SonarCloud`, todos `success`. Los dos specs de la épica (`recovery-readiness-real-api.spec.ts`, `recovery-redeemed-notice-real-api.spec.ts`) existen en `origin/main` y el target `pwa.test.e2e` recorre `pwa/tests/e2e`; **que se ejecutaron se infiere de eso, no de haber leído un informe de test**.
- Las propias historias midieron lo suyo: RR-1 «el spec RR-1 pasa» en local; RR-3 `3 passed` (RR-1 + los dos de RR-3), falsación de dos mutaciones y las filas 4 y 5 de su matriz medidas.
- **Los dos specs que sostienen CAP-1 y CAP-3 hoy afirman otra cosa que al cierre de la épica** (#1204, sección anterior). Un CI verde en `263c7655` prueba el comportamiento actual, no el que la épica entregó. Otros cambios posteriores (por ejemplo `pwa/src/app/backoffice/page.tsx` en #1092) no se re-verificaron a mano.

## Seguimiento de la retro anterior

La retro previa por fecha es `epic-images-retro-2026-08-31.md`. Su sección de action items da 6 resueltos/decididos y un séptimo («¿sigue haciendo falta el check del pase adversarial?») que **se decidió después** (#903, gate retirado). En `sprint-status.yaml` (`action_items:`, líneas 527-575) todos los items de `gdpr-hardening` e `images` están `status: done`; ningún item de una épica anterior queda `open` o `in-progress` (`awk` sobre el bloque → sin coincidencias). **No hay transiciones que proponer.**

Lo que sí se comprobó que se aplicó en esta épica: el objetivo de ~70 ficheros por PR (RR-1 47, RR-2 19, RR-3 6, todos por debajo), las tres capas por historia y el diferido-como-historia (hallazgos 8 y 9).

## Action items

Propuestos, no aplicados salvo lo marcado.

| ID | Acción | Dueño | Estado |
|---|---|---|---|
| **A1** | Retirar del árbol `rr-1-recovery-secret-readiness-warning.md` y `spec-rr-1-recovery-secret-readiness-warning.md` y corregir la línea 18 del tablero congelado («Keys are the story file names»), que pasa a ser falsa; las claves `rr-1-…` del tablero son nombres y se quedan. Épica cerrada, #1073 mergeada y sin `@accepted-risk` en ninguno (`grep -c` → 0); lo único del árbol que los nombra es el tablero (`grep -rIl`). La regla de borrado exige épica `done` y el tablero dice `in-progress` por diseño: ese predicado se lee de git (los tres PRs mergeados), no del marcador. **Comprobado en el árbol (consulta a Codex y a Winston, ambos con `file:line`):** viven fuera del spec la banda como primer hijo de `<main>` (`pwa/DESIGN.md` «NoticeBanner», `BackOfficeLayoutClient.tsx`, `backOfficeLayoutRecoveryNotice.test.tsx`), `unknown` ≠ `false` (`RecoveryReadiness.ts:7-12`), `live` en servidor (`RecoverySecret.php:142`) y el contrato del `globalSetup`/presupuesto de pruebas de contraseña (docblocks de `global-setup.ts` y del spec). **Precondición que sí bloquea:** el porqué de que el proveedor viva en `infrastructure/ui/` y no en `application/` (un `.tsx` no entra en `application/`, que aloja hooks) está solo en el Spec Change Log de `spec-rr-1-…md:112`; una línea en el docblock de `RecoveryReadinessProvider.tsx` o en `docs/architecture-pwa.md` lo cierra antes de borrar. **Ejecutado 2026-12-01** (decisión 3/3): la frase está ya en `docs/architecture-pwa.md` (`context/shared/access/`) y los dos ficheros salen del árbol en esta PR. | Sergio | **hecho** |
| **A2** | `sprint_status.py update` y `detect-epic --epic` solo aceptan enteros, y las épicas recientes usan slug (`images`, `gdpr-hardening`, `recovery-readiness`: `sprint-status.yaml` y los tableros scoped). La clave de retro de esta épica se marcó `done` **a mano** (una línea). **`make bmad.status.audit` sigue verde pero no la lee:** `scripts/bmad-status-audit.sh:216,225` salta toda clave `*-retrospective`, así que solo prueba que el YAML sigue parseando (la primera versión de esta retro, y el cuerpo de #1338, decían «verificada con la auditoría»: era un exceso). Tiene precedente (`sprint-status-images.yaml:169`, `epic-*-retrospective: done` en `sprint-status.yaml`) y la clave es dato para humanos, no un control. Arreglar la herramienta es aguas arriba (`.claude/skills/bmad-retrospective` es salida del instalador y un parche local muere en el siguiente `bmad-update`; `_bmad/custom/` está gitignored); no es urgente. **Decidido 2026-12-01 (3/3): se deja así.** Solo valdría abrir algo aguas arriba si otra épica con slug se topa con lo mismo. | Sergio | **cerrado: hecho a mano, sin consumidor que lo lea** |
| **A3** | Regla de proceso: un AC cuya copy nombra un paso o un enlace lista cada destino y comprueba que es alcanzable desde donde se pinta (hallazgo 10). Dónde: `pwa/CLAUDE.md` → «Rendered copy speaks the declared language», o `docs/rules/frontend.md`. **Dos lecturas de la consulta, sin decidir.** Codex: (a), una regla breve en `pwa/CLAUDE.md` aplicada ya, y ningún gate mecánico todavía. Winston: (d) con contador — observada una vez, y la capa Edge la cazó antes de mergear; las dos instancias ya tienen test propio que falla (`loginForm.test.tsx:80`, `recoveryRedeemedNextStep.test.tsx:44`); un gate sobre `Routes.*` no habría visto ninguno de los dos defectos, porque el enlace *faltaba*; una regla de prosa no tiene lector cuando hace falta (el defecto se caza al revisar) y además alcanza a un mail de la API, fuera del alcance de `pwa/CLAUDE.md`; a la segunda instancia, una línea en el brief de la capa Edge. **Decidido 2026-12-01 (2 a 1: Winston y Claude frente a Codex): no se escribe regla ahora; se cuenta.** Disparador: una segunda instancia, o un defecto de este tipo que llegue a `main`. Entonces la frase («copy que nombra un paso lista dónde se alcanza y un test fija el `href`») va en la sección «Code review» del `CLAUDE.md` raíz —no en el «brief de Edge» de Winston, que no tiene sitio durable: lo arma quien lanza las capas y la skill es salida del instalador—. | Sergio | **cerrado: observada 1 vez, a la 2.ª se escribe** |

## Veredicto de aceptación

**accepted-with-open-items** · criterios **declarados** (`SPEC.md`: CAP-1, CAP-2 AC1–5, CAP-3; AC de cada historia).

- **CAP-1** (aviso en toda página de back-office a quien no tiene secreto vivo): entregado en #1073, y la evidencia se ancla a ese commit (ver *Superficie reescrita después de la épica*). Las filas de la matriz I/O (none / vivo / caducado / no-admin / lectura pendiente) tienen test unitario; Behat cubre solo las tres del GET y el e2e de la época cubría «sin secreto → acuña».
- **CAP-2**: AC1–5 sostenidos según los tres triajes; §7 reconciliado.
- **CAP-3**: el spec Playwright existe, está en CI y su falsación se midió.
- **Abiertos** (no bloquean): A1 (artefactos que ya deberían haber salido, con una precondición), A2 (herramienta, sin consumidor), A3 (observada una vez; dos lecturas sin decidir). Los residuales de producto no cuentan como abiertos porque ya tienen registro y aceptación fechada en §7.
- Ninguna historia sin terminar (comprobado por git, no por el script; ver *Resumen*). La retro **no ejercitó el sistema**, y el verdicto lo dice: se apoya en CI y en las mediciones de las historias.

## Consulta externa

Codex (`codex exec -s read-only`) y Winston (subagente de solo lectura con la persona del arquitecto) refutaron la primera versión de esta retro (#1338). Ambos dieron por defendible `accepted-with-open-items`; Codex halló dos excesos (la cobertura e2e de la matriz de CAP-1 y la «verificación» con la auditoría), Winston halló #1204, el recuento de `medium` de RR-1, la proporción de la banda `expired`, las citas que A1 dejaba colgando y la precondición del proveedor. Cada afirmación se contrastó en el árbol antes de corregir; las discrepancias (A3) quedan abiertas. Esta versión las corrige.

## Decisiones tomadas entre Winston, Codex y Claude (2026-12-01)

Las tomó el trío por delegación expresa de Sergio («decid entre los tres»); cada una consta con el reparto de votos.

| Decisión | Resultado | Votos | Razón decisiva |
|---|---|---|---|
| A1: retirar los dos artefactos de RR-1 | **Hecho** en esta PR | 3 a 0 | Winston halló la precondición (el porqué del proveedor), Codex verificó que el resto vive fuera; cerrada en `docs/architecture-pwa.md`. |
| A2: slug en `sprint_status.py` | **Se deja** | 3 a 0 | Clave sin lector; un parche local muere con `bmad-update`. |
| A3: regla sobre copy que nombra pasos | **No se escribe; se cuenta** | 2 a 1 (Codex en contra) | Un caso, ya clavado por test en sus dos instancias; un gate sobre `Routes.*` no habría visto ninguno. Disparador y sitio durable fijados en A3. |
| `markRecoveryRedeemed()` y `markSessionRedeemed()` | **No se unifican** | 2 a 1 (Winston en contra, y solo para proponerlo) | Codex: representan estados con vencimientos distintos —un único booleano haría que consumir el aviso pudiera volver a bloquear al administrador que acaba de usar su secreto—, así que unir solo agruparía dos llamadas de un único sitio. El e2e (`recovery-redeemed-notice-real-api.spec.ts:153`) ya fija el efecto conjunto. Disparador: un tercer consumidor, o un bug con una marca puesta y la otra no. |

## Preguntas abiertas

1. El fichero de 810 líneas `BackOfficeLayoutClient.tsx` no lo motiva ningún hallazgo de esta épica más allá del tamaño (hallazgo 7); no se propone partirlo.
2. Si Sergio prefiere que esta retro ejercite el flujo en un stack real, el hueco es la sección *Verificación de comportamiento*; hoy solo hay evidencia de CI.
