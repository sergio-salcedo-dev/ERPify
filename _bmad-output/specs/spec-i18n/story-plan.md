# Story plan — order, size, acceptance

Sizes: S ≤ 1 day · M 2–3 days · L about a week. **AP** = owes a recorded adversarial pass. Every story owes the
three review layers.

## Order and parallelism

```
i18n-1 ─┬─► i18n-2 ─┬─► i18n-8 ─┐
        │           ├─► i18n-9 ─┼─► i18n-10 ─► i18n-11 ─► i18n-12
        │           └─► i18n-3 ─┐
        ├─► i18n-7 ─────────────┘ (i18n-7 joins at i18n-12)
        └─► i18n-4 ─┬─► i18n-5
                    └─► i18n-6   (also needs i18n-3; i18n-3 also needs PR #1416)
```

After i18n-1: i18n-2, i18n-4 and i18n-7 run in parallel (PWA shell, API, formatting — disjoint files). After
i18n-2: i18n-8 and i18n-9 in parallel (separate namespace files). i18n-3 and i18n-4 both touch `api/`; they share
no file but must not share a migration window. i18n-12 is last.

| Id | Size | AP | Depends on | Capabilities |
|---|---|---|---|---|
| i18n-1 | L | yes | — | CAP-1, CAP-2, CAP-8 |
| i18n-2 | M | no | i18n-1 | CAP-1, CAP-3 |
| i18n-3 | M | yes | i18n-2, PR #1416, OQ-3 | CAP-4 |
| i18n-4 | L | yes | i18n-1 | CAP-5, CAP-8 |
| i18n-5 | M | yes | i18n-4 | CAP-5, CAP-8 |
| i18n-6 | L | yes | i18n-3, i18n-4, OQ-4 | CAP-6, CAP-8 |
| i18n-7 | M | no | i18n-1 | CAP-7 |
| i18n-8 | M | no | i18n-2 | CAP-1 |
| i18n-9 | L | no | i18n-2 | CAP-1 |
| i18n-10 | M | no | i18n-8, i18n-9 | CAP-1 |
| i18n-11 | L | no | i18n-10, OQ-6 | CAP-1 |
| i18n-12 | S | no | all | CAP-1, CAP-8 |

## Acceptance criteria

### i18n-1 — Foundation and the sign-in slice

1. `next-intl` installed; `make pwa.quality` green under TypeScript 6 and `next build` green under Turbopack. If
   either fails, stop and report before any catalogue work.
2. `context/shared/i18n`: `Locale`, `parseLocale` (allowlist) and the resolution order of `locale-resolution.md` —
   unit tests cover an unknown cookie value, a hostile one (`../`, markup, 4 KiB), a weighted `Accept-Language`, and
   none.
3. `<html lang>` equals the resolved locale: a server render test per locale, and an e2e assertion on the raw
   response body.
4. The `(auth)` login page and its form render from catalogues in `en` and `es`; an e2e signs in under each.
5. `tests/i18n-catalogue-parity.test.ts` exists and is falsified in the PR body: a deleted key, an unused key, an ICU
   argument changed in one locale and a computed key each red it.
6. `tests/ui-copy-language.test.ts` is replaced with its two subjects; its pinned regression cases still pass.
7. `tests/hardcoded-copy.test.ts` exists with the measured ceiling; adding one literal reds it.
8. The dependency-cruiser layering rule exists and is shown non-vacuous in
   `dependency-cruiser-rules-are-not-vacuous.test.ts`.
9. Root `CLAUDE.md` and `pwa/CLAUDE.md` copy rules are rewritten for the new state; `docs/architecture-pwa.md` gains
   the module.

### i18n-2 — Switcher, shell, route titles, glossary

1. A language switcher on the auth pages and in the back-office (profile settings and the shell); the choice
   survives a reload and a new tab — e2e.
2. The switch writes only an allowlisted token to the cookie — unit test on the writer.
3. Back-office shell (layout, menu, "Go to" palette, planned-module page, error pages) renders from catalogues; the
   ceiling drops by the migrated count.
4. `tests/backoffice-route-titles.test.ts` reads catalogue keys and asserts distinct titles per locale; the migrated
   routes declare `generateMetadata`.
5. `glossary.md` added to this folder (OQ-5) and listed in `companions:`.

### i18n-3 — Language in `UserPreferences`, cross-device (AP)

1. `language` is a nullable enum on `UserPreferences` with a behaviour (`chooseLanguage`), a reversible migration and
   a `CHECK`; `make db.diff` is empty afterwards.
2. `GET`/`PUT /api/v1/me/preferences` carry it: `null` is an answer only, an unknown value is 422, the write stays one
   statement and idempotent — functional tests, and a Behat scenario.
3. `make sf.routes.manifest` unchanged; the generated PWA contract regenerated; `api-endpoint-contract.test.ts` green.
4. Erasure still deletes the row: the existing purge test covers a row holding a language; `php.lint.person-reference`
   green.
5. PWA reconciliation follows the table in `locale-resolution.md`: a test per row, plus the refused write: the page
   stays and the person is told (`docs/adr/user-preferences.md` D15).
6. `docs/adr/user-preferences.md` gains the decision; `docs/architecture-api.md` updated.

### i18n-4 — API translator and localised problems (AP)

1. `symfony/translation` in `require`, translator on in every environment; `make php.lint.prod-container` and
   `composer.check.missing-deps` green; every existing error-contract feature passes unchanged.
2. `Locale` enum and negotiation from `Accept-Language` against the allowlist; no header → `en` — unit tests for
   weights, wildcards, an unknown tag and a hostile value.
3. `title` is localised where `ProblemDetails` is rendered, and a problem with a `detail` is answered whole in
   English (decision by director under the owner's delegation); a Behat scenario per representative marker
   asserts Spanish under `es`, identical `type`/`status`/extensions, `Content-Language` and `Vary`.
4. The per-error log line and the Sentry event are byte-identical under `en` and `es` — functional test.
5. `make php.lint.translation-coverage` exists; a type without an `es` title and an orphan `es` entry each red it;
   the gate is classified in `api/.artifact-gate-placement`.
6. The PWA HTTP client sends the active locale; its three client-minted types render from the PWA catalogue;
   `client-minted-problem-types.test.ts` green.
7. `docs/api-error-contract.md` states what localisation may change (NFR26); `make php.lint.error-contract` green.

### i18n-5 — Localised validation messages (AP)

1. Built-in constraint violations are Spanish under `es` (vendor catalogue); every custom message has an `es` entry —
   the coverage gate reds on a missing or orphan one.
2. `ConstraintMessageValueGateTest` covers translations: a planted `{{ value }}` in an `es` entry reds it.
3. The denormalisation `hint` path (`docs/api-error-contract.md`, "`message` selection") is localised or explicitly
   left English with the reason recorded there; the backslash rule still holds — the existing feature plus an `es`
   scenario.
4. `violations[].field` and `code` are identical across locales — Behat.

### i18n-6 — Mails in the recipient's language (AP)

1. `RecipientLocale` port in `Shared`, implemented in `Iam/Preferences`; `make php.lint.bounded-context` and
   `php.deptrac` green with no new allowlist line.
2. Each of the eight mails has `en` and `es` subject, text and HTML in the mail catalogue; a test per mail per locale.
3. Resolution order as in `locale-resolution.md`, including a recipient with no account — unit tests; a worker-run
   test with no request in scope.
4. No locale and no person id is added to any event or queued message; `make php.lint.persistent-transport` green.
5. Every step a mail names is asserted reachable per locale (the lockout mail, the password-changed mail).
6. `MailAssemblyBoundaryGateTest` green with its set unchanged; an argument in a Spanish HTML body is escaped — test
   with markup in the argument.
7. The language lookup adds no observable difference between a known and an unknown address on the password-reset
   request — stated and tested, since that route answers identically for both.

### i18n-7 — Locale-aware formatting

1. `DateTimeProvider` formats by the active locale through the fixed map; `en` output is byte-identical to today's —
   existing tests unchanged, new `es` cases.
2. A `NumberFormatter` port (number, money, percentage) with `en-GB` and `es-ES` cases.
3. `DateField` follows the language of its surface (label hint, placeholder, tooltip). `DatePickerField` keeps the
   native control: the browser draws it in its own language (the order measured in Chromium, which ignores `lang`) and
   offers no way to set the first day of the week, so only its label follows.
4. A gate refuses `Intl.*` and `toLocale*` outside the two adapters; a planted call reds it.
5. An unmigrated surface formats in English for a Spanish reader: `<SurfaceLanguage>` declares the language to
   assistive technology and to the formatters at once. A later story deletes that wrapper, not a bare attribute.

### i18n-8 — Banks and bank accounts

1. Every route under `banks` and `bank-accounts` (lists, detail, forms, dialogs, evidence, empty states, toasts)
   renders from catalogues in both locales; the ceiling drops by the migrated count.
2. The route titles are already catalogue keys (i18n-2): the pages take their headings from the same words, and each
   page translated drops its `lang="en"`.
3. An e2e walks list → detail → edit under `es`.

**Split with i18n-9.** The shared components these pages render keep their English, declared inside the component, so the
change that translates one drops the declaration with the literal. i18n-9 translates and undeclares: `DataTable`,
`RecordSheet`, `DeleteResourceButton` (its failure toast included), the bulk-delete bar, `ResourceColumnPicker`,
`ResourceViewToggle`, `DensityToggle`, `CorrelationIdChip`, `ProblemDisplay`, `MutationError`, `AsyncBoundary`,
`ImageUploadField`, the dialog's close button, `CurrentPasswordDialog` and `RecordHistory`. The live-region announcements go with them: `announce()` writes into a
region on `<body>` that takes the page's language, so the ones of `useCopyToClipboard` ("Message copied") and
`ImageUploadField` ("Bank logo saved.", "Bank logo removed.") are read as Spanish until they are translated. With them go, in the
banks and bank-accounts files: the `SurfaceLanguage` around both bulk bars and around the bank logo field, `EnglishRecordHistory`, the nouns
passed in English ("bank", "account", "Bank logo") and `ownerLang`. `tests/app/backoffice/banks/banksInSpanish.test.tsx`
and `bankAccountsInSpanish.test.tsx` red on a declaration left behind. `useResourceList` takes its sentences from the
page (`copy`); its English arm goes when the users list passes its own.

### i18n-9 — Identity, audit and shared components

1. `users`, `profile`, the remaining `(auth)` routes, `audit` and the `components/erpify`
   primitives with built-in copy render from catalogues; the ceiling drops accordingly. Done in i18n-2: the `(errors)`
   pages, the profile settings page and the switcher, sidebar and shell primitives. Translating the recovery-secret
   panel changes the label the shell's Spanish recovery notice quotes; a test ties the two.
2. Accessible names of shared primitives are translated (`aria-label`, live-region announcements);
   `live-region-surfaces.test.ts` and `password-input-adoption.test.ts` green.
3. Copy that names a step (recovery screens, second-factor panels) is asserted reachable per locale.

### i18n-10 — Remaining production surfaces

1. Organization, health, what the planned-module pages read from `roadmap.ts`,
   and the landing page render from catalogues. Done in i18n-2: the dashboard, settings and the
   planned-module pages' own copy.
2. Dev-only surfaces declare `lang="en"` on their root; the hardcoded-copy gate asserts it.
3. The ceiling equals the count left in long-form pages only.

### i18n-11 — Long-form content (roadmap, docs, about)

1. Their prose renders from catalogues in both locales, or — if the owner cuts it (OQ-6) — their containers declare
   `lang="en"` and the story closes with that single change.
2. `roadmap.ts` keeps identifiers (codes, statuses) as data and moves prose to keys; `plannedModules.test.tsx` green.

### i18n-12 — Close

1. The ceiling is zero and `tests/hardcoded-copy.test.ts` is an absolute rule.
2. One e2e walks sign-in, banks and profile under `es` and under `en`.
3. The remaining roadmap module 0.6 submodules are marked done (each story keeps the status and the notes it makes
   false up to date); `docs/product-roadmap.md`, `docs/architecture-pwa.md`,
   `docs/architecture-api.md`, `docs/deployment-guide.md` (`APP_DEFAULT_LOCALE`) and both `CLAUDE.md` files describe
   the final state.
