# Brownfield — what the tree holds (measured 2026-12-24, `origin/main` 31117cad)

## PWA

| Fact | Value |
|---|---|
| `ts`/`tsx` files under `pwa/src` | 585 |
| JSX text nodes with words | 521 |
| Literal copy attributes (`aria-label`, `title`, `placeholder`, `label`, `alt`, `description`) | 450 |
| Multi-word string literals outside JSX attributes (upper bound; includes non-copy) | 1,416 |
| Page routes / files declaring `metadata` | 74 / 76 |
| `getBy*` assertions in `pwa/tests` / e2e specs | 527 / 38 |
| `Intl.NumberFormat` or `toLocale*` call sites | 0 |

Copy sites by surface (same walk): roadmap 519 · banks 282 · users 197 · bank-accounts 156 · audit context 147 ·
profile 117 · dev-tools 103 · about 102 · `(auth)` 64 · back-office shell (`_components`, `_lib`, layout client) 142 ·
shared error 51 · docs 46 · shared access 43.

- `app/layout.tsx` fixes `lang="en"` and already renders per request (it reads `headers()` for the CSP nonce), so
  resolving a locale per request costs no static prerender.
- `DateFnsDateTimeProvider` fixes `DISPLAY_LOCALE = "en-GB"` in static `Intl` formatters. The roadmap note
  "dateTimeProvider already formats per locale" is false today.
- No locale cookie; the only request hook is `proxy.ts` (nonce, Sentry tunnel limit, dev-tools 404).
- `ProblemDisplay` and `MutationError` render `problem.title`, `problem.detail` and `violations[].message` as the API
  sent them; recovery actions are chosen by `switch (problem.type)`.
- Gates that read copy: `tests/ui-copy-language.test.ts` (Spanish detector over the AST),
  `tests/backoffice-route-titles.test.ts` (literal `metadata.title`, distinct per tree).

## next-intl

`npm view next-intl`: 4.17.5; peers `next ^12 … ^16`, `react ^16.8 … ^19`, `@types/react` optional. The tree runs
`next ^16.4.5`, `react ^19.3.1`, `typescript ^6.0.3`. No `typescript` peer is declared, so TypeScript 6 is neither
admitted nor refused by the package. It depends on `@swc/core` and an extractor plugin; their behaviour under
Turbopack is unmeasured.

## API

- Translator is off in dev and test (`config/packages/translation.yaml`): `symfony/translation` is `require-dev`
  through Behat, and enabling it there only would diverge from `--no-dev` production. `symfony/intl` is in `require`.
  No `translations/` directory.
- 111 `title:` literals across 113 `DomainException` subclasses; 37 custom constraint `message:` literals in 42 files
  declaring `#[Assert]`; `violations[]` items are `{field, message, code}`.
- 72 Behat features hold 68 title assertions, all English.
- Mail: no Twig template. Eight mails are PHP strings assembled by a sender and sent through `RedactingMailer`:
  password reset, password changed, account locked, administrator lockout alert, second-step notice, second factor
  enabled, invitation, bank changed. Senders receive a recipient email only.

## Preferences (PR #1416, open)

`Iam/Preferences` · `UserPreferences(userId, theme)` · `GET`/`PUT /api/v1/me/preferences` (the `PUT` replaces the whole
set and refuses unknown members) · `CHECK` on `theme` in the migration only · erased by `PurgeUserPreferences` · read
once per sign-in by `ThemePreferenceProvider`. Its ADR (`docs/adr/user-preferences.md`) names language as a field
waiting for this epic.
