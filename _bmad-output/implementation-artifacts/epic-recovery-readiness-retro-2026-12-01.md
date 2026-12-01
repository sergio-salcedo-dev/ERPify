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
  - *Disponible:* `SPEC.md`, `stories.yaml`, `.memlog.md` y los dos ficheros de historia, **leídos de git** porque la carpeta se borró en #1094 (`git show 2a84ac7d^:_bmad-output/specs/spec-recovery-readiness/…`); `spec-rr-1-…md` y `rr-1-…md` (aún en el árbol); `git_evidence.py` sobre el rango; el tablero congelado; CI de `main`; los comentarios de PR.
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
| RR-1 | Blind, Edge, Verification Gap y Acceptance Auditor, en paralelo y solo lectura, en la sesión de implementación (`spec-rr-1-…md:105,116`) | 22 filas; 5 `medium` aplicados |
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
| 12 | **Residuales de producto, ya con dueño.** Un canje cuya sonda de sesión falla no recibe toast ni aviso; el aviso vive en memoria de pestaña y se pierde con recarga o con una sonda que falla mientras se muestra; un administrador cuyo secreto caducó solo recibe el banner. Están en §7 y **aceptados por Sergio el 2026-11-05 al cerrar #602** (`PRODUCTION_SECURITY_CHECKLIST.md:1514-1530` y siguientes). | §7 | **Aceptar** — registro existente; no se duplica aquí ni en una issue. |
| 13 | **Residuales de la prueba de navegador.** La organización e2e tiene un segundo ADMIN; el burn-in `--repeat-each=10` solo ejecuta la repetición 0 de los dos specs (presupuesto de 10 pruebas de contraseña / 15 min por identidad); la siembra no repara una identidad dedicada ya bloqueada o con otra contraseña (rechazado en review: ningún spec la produce). CI de `main` en `263c7655` verde con los dos shards de `PWA (E2E)` en `success`; `PWA Burn-In` figura `skipped` (es semanal). | story RR-3 *Riesgos residuales* · `gh run view 46719284094` | **Aceptar**. |

## Verificación de comportamiento

**No se ejercitó el sistema en esta sesión.** No se levantó el stack ni se corrió Playwright. Lo que sustituye, y su límite:

- CI de `main` en `263c7655` (`46719284094`): `PWA (E2E) [shard 1/2]` y `[shard 2/2]`, `API Behat`, `API Tests (PHPUnit)`, `API Lint`, `PWA (Node)` y `SonarCloud`, todos `success`. Los dos specs de la épica (`recovery-readiness-real-api.spec.ts`, `recovery-redeemed-notice-real-api.spec.ts`) existen en `origin/main` y el target `pwa.test.e2e` recorre `pwa/tests/e2e`; **que se ejecutaron se infiere de eso, no de haber leído un informe de test**.
- Las propias historias midieron lo suyo: RR-1 «el spec RR-1 pasa» en local; RR-3 `3 passed` (RR-1 + los dos de RR-3), falsación de dos mutaciones y las filas 4 y 5 de su matriz medidas.
- Cambios posteriores a la épica sobre ficheros que ella tocó (por ejemplo `pwa/src/app/backoffice/page.tsx` en #1092) no se re-verificaron a mano.

## Seguimiento de la retro anterior

La retro previa por fecha es `epic-images-retro-2026-08-31.md`. Su sección de action items da 6 resueltos/decididos y un séptimo («¿sigue haciendo falta el check del pase adversarial?») que **se decidió después** (#903, gate retirado). En `sprint-status.yaml` (`action_items:`, líneas 527-575) todos los items de `gdpr-hardening` e `images` están `status: done`; ningún item de una épica anterior queda `open` o `in-progress` (`awk` sobre el bloque → sin coincidencias). **No hay transiciones que proponer.**

Lo que sí se comprobó que se aplicó en esta épica: el objetivo de ~70 ficheros por PR (RR-1 47, RR-2 19, RR-3 6, todos por debajo), las tres capas por historia y el diferido-como-historia (hallazgos 8 y 9).

## Action items

Propuestos, no aplicados salvo lo marcado.

| ID | Acción | Dueño | Estado |
|---|---|---|---|
| **A1** | Retirar del árbol `rr-1-recovery-secret-readiness-warning.md` y `spec-rr-1-recovery-secret-readiness-warning.md` y corregir la línea 18 del tablero congelado («Keys are the story file names»), que pasa a ser falsa; las claves `rr-1-…` del tablero son nombres y se quedan. Épica cerrada, #1073 mergeada y sin `@accepted-risk` en ninguno (`grep -c` → 0); lo único del árbol que los nombra es el tablero (`grep -rIl`). **Antes de borrar:** comprobar que las decisiones duraderas de RR-1 (banda dentro de `<main>`, `unknown` ≠ `false`, el estado del shell en el proveedor, el bootstrap e2e) viven en `pwa/DESIGN.md` / `docs/architecture-*.md` / comentarios del código, no solo en el spec. | Sergio | propuesto |
| **A2** | `sprint_status.py update` y `detect-epic --epic` solo aceptan enteros, y las épicas recientes usan slug (`images`, `gdpr-hardening`, `recovery-readiness`: `sprint-status.yaml` y los tableros scoped). La clave de retro de esta épica se marcó `done` **a mano** (una línea; verificada con `make bmad.status.audit`). Proponer a quien mantenga la skill (`.claude/skills/bmad-retrospective` es salida del instalador) aceptar un slug, o recoger la limitación en `_bmad/custom/`. | Sergio | **hecho a mano** en esta PR; arreglo de herramienta pendiente |
| **A3** | Regla de proceso: un AC cuya copy nombra un paso o un enlace lista cada destino y comprueba que es alcanzable desde donde se pinta (hallazgo 10). Dónde: `pwa/CLAUDE.md` → «Rendered copy speaks the declared language», o `docs/rules/frontend.md`. **No se redacta hasta que Sergio decida dónde**, para no crecer reglas sin dueño. | Sergio | pendiente de decisión |

## Veredicto de aceptación

**accepted-with-open-items** · criterios **declarados** (`SPEC.md`: CAP-1, CAP-2 AC1–5, CAP-3; AC de cada historia).

- **CAP-1** (aviso en toda página de back-office a quien no tiene secreto vivo): entregado en #1073; las filas de la matriz I/O (none / vivo / caducado / no-admin / lectura pendiente) tienen test unitario, Behat (`recovery_secret_read.feature`) y e2e real.
- **CAP-2**: AC1–5 sostenidos según los tres triajes; §7 reconciliado.
- **CAP-3**: el spec Playwright existe, está en CI y su falsación se midió.
- **Abiertos** (no bloquean): A1 (artefactos que ya deberían haber salido), A2 (herramienta), A3 (decisión de dónde escribir una regla). Los residuales de producto no cuentan como abiertos porque ya tienen registro y aceptación fechada en §7.
- Ninguna historia sin terminar (comprobado por git, no por el script; ver *Resumen*). La retro **no ejercitó el sistema**, y el verdicto lo dice: se apoya en CI y en las mediciones de las historias.

## Preguntas abiertas

1. ¿Quieres que el fichero de 810 líneas `BackOfficeLayoutClient.tsx` sea un argumento para partirlo? No lo propongo: no hay un hallazgo de esta épica que lo motive más allá del tamaño (hallazgo 7).
2. ¿Dónde vive la regla de A3, o no merece regla?
3. Si prefieres que esta retro ejercite el flujo en un stack real antes de cerrarse, el hueco es la sección *Verificación de comportamiento*; hoy solo hay evidencia de CI.
