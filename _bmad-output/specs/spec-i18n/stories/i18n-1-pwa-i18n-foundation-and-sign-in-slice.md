---
title: 'i18n-1: PWA i18n foundation and the sign-in slice in English and Spanish'
type: 'feature'
created: '2026-12-24'
status: 'done'
baseline_commit: '0295a78fbf7e53bf2952a41e3a316afb338a4546'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/locale-resolution.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** The PWA speaks only English under a fixed `lang="en"`, and nothing in the tree can render a
second language or stop new English-only copy arriving.

**Approach:** Prove `next-intl` (no locale routing) under TypeScript 6 and Turbopack first. Then add a shared
i18n module that resolves an allowlisted locale once per request on the server, drive `<html lang>` and the
messages from it, move the sign-in form to catalogues in `en` and `es`, and put three gates over the state:
catalogue parity, a hardcoded-copy ratchet, and the Spanish detector over its two new subjects.

## Boundaries & Constraints

**Always:** the locale is a closed set (`en`, `es`) and every cookie or header value passes `parseLocale`
before use; resolution order is cookie → `Accept-Language` → installation default; the installation default
is `APP_DEFAULT_LOCALE`, shipped `es` (owner, 2026-12-24); no catalogue is selected by a path built from a
request value; `next-intl` never reaches `context/**/domain` or `application`; English is the source of the
key set with no runtime fallback; no `data-testid`, role or route changes; existing English assertions stay
untouched.

**Never:** a locale segment in the URL; the language switcher or any cookie writer (i18n-2); the stored
preference (i18n-3); API translations; any page beyond sign-in; the date and number formatter (i18n-7); rich
text or markup in a message; `overrides`, `--legacy-peer-deps`, `skipLibCheck` changes or a canary to make the
library fit.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Cookie wins | cookie `es`, `Accept-Language: en` | `lang="es"`, Spanish messages | N/A |
| Header wins over default | no cookie, `Accept-Language: en-US,en;q=0.9`, default `es` | `lang="en"` | N/A |
| Weighted header | `en;q=0.3, es;q=0.9` | `es` | N/A |
| Nothing asks | no cookie, no header | installation default (`es` when unset) | N/A |
| Unsupported cookie | cookie `fr`, header `es-ES` | `es` | cookie passed over |
| Hostile cookie | `../../messages/es`, markup, 4 KiB | falls through to header, then default | value never rendered or used as a path |
| Hostile header | markup, `es;q=high`, 4 KiB of ranges | no answer from the header | bounded number of ranges read |
| Setting outside the allowlist | `APP_DEFAULT_LOCALE=../en` | `es` | N/A |

</frozen-after-approval>

## Code Map

- `pwa/src/context/shared/i18n/domain/` -- `Locale`, `parseLocale`, `negotiateLocale`, `resolveLocale`, `installationDefaultLocale`; no framework import.
- `pwa/src/context/shared/i18n/infrastructure/` -- `request.ts` (next-intl request config), `catalogues.ts` (static registry), `next-intl.d.ts` (typed keys).
- `pwa/messages/{en,es}/auth.json` -- the sign-in catalogue.
- `pwa/next.config.ts` -- `createNextIntlPlugin` with the request-config path, inside `withSentryConfig`.
- `pwa/src/app/layout.tsx` -- `lang={locale}` and `NextIntlClientProvider`.
- `pwa/src/app/(auth)/_components/LoginForm.tsx` -- the migrated surface (its page keeps a literal `metadata.title`).
- `pwa/.dependency-cruiser.cjs` -- rule `i18n-library-stays-out-of-domain-and-application`.
- `pwa/tests/_intl.tsx`, `pwa/tests/_catalogues.ts` -- the test wrapper and the on-disk catalogue reader.
- `compose.yaml`, `.env.prod.example`, `pwa/.env.example`, `pwa/playwright.config.ts` -- the deploy-time default and the e2e browser locale.

## Tasks & Acceptance

**Execution:**
- [x] `pwa/package.json` -- add `next-intl@4.17.5` (exact) and prove typecheck, Turbopack build and dev render before anything else -- done-checkpoint "library proven or stop".
- [x] `pwa/src/context/shared/i18n/domain/*` -- locale allowlist, negotiation, resolution -- AC2.
- [x] `pwa/src/context/shared/i18n/infrastructure/*`, `pwa/next.config.ts`, `pwa/src/app/layout.tsx` -- server-resolved locale, `lang`, provider -- AC3.
- [x] `pwa/messages/*`, login page and form -- sign-in in `en` and `es` -- AC4.
- [x] `pwa/tests/i18n-catalogue-parity.test.ts` -- parity gate -- AC5.
- [x] `pwa/tests/ui-copy-language.test.ts` -- two subjects, detector kept -- AC6.
- [x] `pwa/tests/hardcoded-copy.test.ts` -- ratchet at the measured count -- AC7.
- [x] `pwa/.dependency-cruiser.cjs` -- layering rule -- AC8.
- [x] `CLAUDE.md`, `pwa/CLAUDE.md`, `docs/architecture-pwa.md`, `docs/adr/i18n.md`, `docs/deployment-guide.md` -- the new state -- AC9.

**AC → test matrix** (story-plan.md, i18n-1):

| AC | Proven by |
|---|---|
| 1 library under TS 6 and Turbopack | `npm run typecheck`, `npm run build` (Turbopack), `next dev --turbo` render — see Verification |
| 2 allowlist and resolution order | `tests/context/shared/i18n/locale.test.ts`, `tests/context/shared/i18n/requestConfig.test.ts` |
| 3 `<html lang>` per locale | `tests/app/rootLayoutLang.test.tsx`; e2e `tests/e2e/frontoffice/login-locale.spec.ts` (raw body) |
| 4 sign-in from catalogues in both | `tests/app/(auth)/loginFormLocale.test.tsx` (es), the three existing `loginForm*.test.tsx` (en, unchanged assertions); e2e sign-in under es in `login-locale.spec.ts`, under en in `backoffice/login.spec.ts` |
| 5 parity gate, falsified | `tests/i18n-catalogue-parity.test.ts` + mutations below |
| 6 copy-language gate replaced | `tests/ui-copy-language.test.ts` (pinned cases unchanged, two new subjects) |
| 7 ratchet | `tests/hardcoded-copy.test.ts` (ceiling 1192: 1187 measured on the branch, 1192 after merging `main` at #1416, which added five literals before the ratchet existed) |
| 8 layering rule, non-vacuous | `tests/dependency-cruiser-rules-are-not-vacuous.test.ts` + planted imports below |
| 9 docs | the files named above |

## Implementation Notes

- **Library proof (before any catalogue work).** `next-intl` 4.17.5, Next 16.4, TypeScript 6.0, Node 24.24.
  `tsc --noEmit` exit 0. `next build` exit 0 in 59 s, Turbopack (`.next/turbopack` marker). `next start` and
  `next dev --turbo` each answered `/login` with `lang="es"` and `Iniciar sesión` for `Cookie: erpify-locale=es`
  and for `Accept-Language: es-ES,…`, and `lang="en"` / `Sign in` with neither; cookie `../../etc` fell through.
  The page renders with no API. `npm audit`: 0. Lock delta: 47 entries added (25 installed on linux-x64), none
  changed or removed. With `skipLibCheck` off the library adds one error (its plugin's types import
  `webpack`); the tree's setting was not touched.
- **Owner answers arrived mid-story** (2026-12-24): default language Spanish, configurable per deployment;
  language stored on `UserPreferences`. Both are in the memlog as `(decision by user)` and `SPEC.md`
  shows OQ-1 and OQ-3 as answered.
- **Falsification, on the real tree** (each run of the named gate, then restored):
  delete `login.signedIn` from `es` → parity red (`answer the same keys`); delete it from `en` → red (keys,
  usage); add an unused key to both → red (`none unused`); `{max, number}` → `{maximo, number}` in `es` → red
  (ICU arguments); `t(\`login.${"submit"}\`)` → red (not followable); blank value → red; a namespace file in
  `es` only → red (files, registry, keys); one JSX literal added to `LoginForm` → ratchet red; a Spanish value
  in `messages/en` → copy-language red; a Spanish literal in `LoginForm` → copy-language red;
  `t("login.submitt")` → `tsc` TS2345. Layering: `next-intl` imported in `i18n/domain/Locale.ts` → depcruise
  exit 3; imported through a helper in `infrastructure` from `LoginSchema.ts` → exit 1.
- **A measured miss:** `"Sesión iniciada"` planted in the English catalogue first read as clean. `sesión` /
  `sesion` joined the lexicon and the string is pinned.
- **Tests were not all red-first.** The domain functions and their tests were written together; the gates'
  engines were falsified afterwards by the mutations above rather than by a failing first run.
- **Decisions taken under the delegation** are in the memlog (plugin without experimental options; static
  registry; one followable usage shape; ratchet by equality; validation copy by issue code; slice boundary;
  Spanish register; `APP_DEFAULT_LOCALE` wiring).
- **Left English on the sign-in screen under `es`**, each declaring `lang="en"` except the two titles (owned by i18n-9 / i18n-10): `SecondStepCodeForm`'s
  heading and three notices, `SecondFactorCodeField`, `AccessWall`, `PasswordInput`'s toggle name,
  `FormField`'s "(required)" suffix, the root `metadata` title and description, and the sign-in route's own
  `metadata.title` (see the next note).
- **Route titles stay literal until i18n-2.** `tests/backoffice-route-titles.test.ts` covers the `(auth)`
  tree too and refuses `generateMetadata` (its extractor reads a static `metadata` literal). Moving the
  sign-in title to a key was tried and reddened two of its claims, so `(auth)/login/page.tsx` is unchanged
  and the gate untouched. In i18n-2 a route declares `generateMetadata` resolving
  `(await getTranslations("<namespace>"))("…title")`; the gate's extractor reads that key instead of a
  literal, resolves it in every locale's catalogue, and keeps its three claims (a title for every route,
  distinct per tree and per locale, none on the segment layout), dropping only the refusal of
  `generateMetadata`.

- **The first CI run failed two of the new raw-response specs, and the product was right.** Caddy hands a
  path to the PWA only for a request whose `Accept` holds `text/html`; Playwright's `request` fixture sends
  `*/*`, so `/login` went to Symfony, which answered its own 404 page — and that page declares `lang="en"`,
  so the hostile-cookie spec had passed for the wrong reason. The specs now send `Accept: text/html` and
  assert status 200 and the form's test id before any language claim; they pass locally against the
  production build through Playwright's own request fixture. Not reproducible locally: the Caddy hop itself.

## Verification

On the merged tree (`main` at #1416), Node 24.24:

- `npm run format`, `npm run lint`, `npm run typecheck`, `npm run lint:graph`, `npm run contract:check` -- exit 0 each.
- `npx vitest run` -- 365 files, 3239 passed, 1 skipped, 1 failed: `ThemePreferenceProvider.test.tsx` ("restores the
  previous theme…"), a test `main` brought with #1416; it passed 3 of 3 runs alone and in CI on the same head.
  The run before the merge was 361 of 361 files green.
- `npm run build` -- exit 0, Turbopack, 87 s; `node .next/standalone/server.js` then answered `/login` with
  `lang="es"` for no cookie and no header, `en` for `Accept-Language: en-US`, `es` / `en` for the cookie, and
  `es` for a hostile cookie with `Accept-Language: fr`.
- `api/tests/Unit/Gate` (1123 tests) in a throwaway PHP 8.5 container -- OK, for `compose.yaml`,
  `.env.prod.example` and the docs.
- The four raw-response specs of `login-locale.spec.ts` through an ad-hoc Playwright config against that
  build -- 4 passed. The browser spec and everything behind Caddy: CI only.

On the tree after the review patches (2026-12-25), Node 24.24:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each; `npx vitest run` -- exit 0,
  366 files, 3304 passed, 1 skipped; `npm run build` -- exit 0.
- `next start` on that build with no cookie and no header: `/login` declares `es` with its shared pieces `en`; `/`,
  `/status`, the four token and recovery pages, `/offline` and a 404 declare `en` on their root;
  `Accept-Language: es;Q=0, en;q=0.5` is answered in English.
- `api/tests/Unit/Gate` in a throwaway PHP 8.5 container -- exit 0, 1131 tests; the new `APP_DEFAULT_LOCALE` cases red
  without the script's hunk.
- Every rule added to the parity gate was mutated out in turn, and each time its planted case reddened.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor, on 2026-12-25, at local head `0d288104` (PR #1422). No GRAVE.
The adversarial read owed for the untrusted input (the locale cookie, `Accept-Language`) is the Blind Hunter layer; no
separate pass was run.
Every patch was applied on the PR:

- **Language of parts.** Unmigrated surfaces and the shared English pieces of the sign-in screen declare `lang="en"`;
  the remaining gap (portalled popups, toasts, title and description) is in `docs/adr/i18n.md`.
- **Negotiation.** `es;Q=0` was read as an unweighted request for Spanish; the weight's name is now case-insensitive and
  may be spaced from its value, and a weight that does not parse drops its range.
- **Parity gate.** Call arguments against message arguments, aliased and re-exported factories, dynamic imports, a hook
  keeping a translator in an array, ICU dates, number styles and dotted keys were each unseen; each has a planted case.
- **Explicit locale.** `getTranslations({ locale })` was answered in the request's language.
- **Ratchet.** Character references no longer count as letters; the ceiling did not move. Its net-count nature is stated.
- **Operator error.** `make prod.env.check` refuses an `APP_DEFAULT_LOCALE` that is neither `es` nor `en`.
- **Sign-in.** "Sign in" on a suspended or deactivated wall raised by the login form now returns the form; the enrolment
  gate names the password reset by what it does instead of by a label the reader may see in Spanish.
- **Record.** ADR ownership of D2, the cookie's missing writer, the new publisher scopes, recreate rather than restart.
