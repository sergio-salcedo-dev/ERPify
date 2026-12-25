---
id: SPEC-i18n
companions:
  - brownfield.md
  - locale-resolution.md
  - catalogues-and-gates.md
  - story-plan.md
  - glossary.md
  - ../../../docs/api-error-contract.md
sources: []
---

> **Canonical contract.** This SPEC and the files in `companions:` are the complete, preservation-validated contract for what to build, test, and validate. Source documents listed in frontmatter are for traceability — consult them only if you need narrative rationale or prose color this contract intentionally omits.

# Internationalization (roadmap module 0.6)

## Why

A vision with an accessibility mandate behind it. ERPify serves Spanish construction companies and spoke
only English when this epic opened: `app/layout.tsx` fixed `lang="en"`, so a Spanish string was a defect
announced under the wrong language, and a gate refused it. Roadmap module 0.6 asks for the whole app in English and Spanish with the
language as a user preference, including mails, error messages and local formats. Every surface added before
this lands is one more surface to migrate (measured in `brownfield.md`), and PR #1416 has just built the
aggregate the preference belongs to.

## Capabilities

- **CAP-1**
  - **intent:** A person uses every production surface in English or Spanish.
  - **success:** Under locale `es` no rendered string of a migrated surface is English and the reverse, proven by the catalogue parity gate plus the hardcoded-copy gate reading zero, and an e2e walk of sign-in, banks list and profile in each locale.
- **CAP-2**
  - **intent:** The document declares the language it speaks.
  - **success:** `<html lang>` equals the resolved locale in the server-rendered response, with no hydration mismatch and no flash of the other language; pinned by a server render test per locale and an e2e assertion on the raw response.
- **CAP-3**
  - **intent:** A person switches language from any page, signed in or out, and the choice holds.
  - **success:** The switch re-renders the current route in the chosen language, and a reload, a new tab and a later visit on the same browser keep it.
- **CAP-4**
  - **intent:** A signed-in person's language follows them across devices.
  - **success:** A language stored from device A is applied on device B one request after `/me` at sign-in; a person who never chose keeps the device's language.
- **CAP-5**
  - **intent:** An API error reaches a person in their language.
  - **success:** The same failing request under `Accept-Language: es` and `en` returns the same `type`, `status` and extensions with `title` and `violations[].message` localised and `Content-Language` stating the language (a problem with a `detail` is answered whole in English, (decision by director under the owner's delegation)), while the per-error log line is byte-identical in both.
- **CAP-6**
  - **intent:** A mail reaches its recipient in their language.
  - **success:** Each of the eight mails rendered for a recipient with stored `es` is Spanish in subject, text and HTML, for stored `en` is English, and for a recipient with no preference or no account uses the installation default — with no request in scope (worker).
- **CAP-7**
  - **intent:** Dates, times, numbers and money are written in the language of the surface they are on: the person's, or English on a surface not migrated yet.
  - **success:** One instant and one amount render as `24/12/2026` and `1.234,56 €` on a Spanish surface and in the `en-GB` forms on an English one, through the date-time provider and a number formatter port, with no direct `Intl` or `toLocale*` call left outside them.
- **CAP-8**
  - **intent:** A missing, orphaned or mismatched translation cannot merge.
  - **success:** Deleting one key from either locale, adding an unused key, changing an ICU argument in one locale only, or minting an API problem type, constraint message or mail key without its Spanish entry each turns a gate red in `make pwa.quality` or `make php.quality`.

## Constraints

- **Closed locale set.** The locale is a closed enum on both sides (`en`, `es`). A value from a cookie, header, body or stored row is untrusted and passes `parseLocale` / `Locale::tryFrom` first; an unrecognised one is ignored and never reaches `lang`, a response header, a log line, a file path or a catalogue import.
- **Each side localises what it authors.** The API sends `title` and `violations[].message` localised by `Accept-Language`; a problem with a `detail`, which no producer mints, is answered whole in English (decision by director under the owner's delegation); the PWA sends its active locale on every API request and translates only its own copy, the three client-minted problem types and the recovery labels it selects by `problem.type`. Rule and discarded alternative: `locale-resolution.md`.
- **Machine-readable stays untranslated.** `type`, `status`, `instance`, `correlation-id`, `violations[].field`/`code`, extension keys, log lines, `exception_category`, audit action tokens, resource types, metadata keys, console output and `data-testid` values. Translation happens at the edge that renders a problem or a mail, never where an exception is thrown.
- **No value in a message.** A translation never interpolates a rejected value (`ConstraintMessageValueGateTest` binds translations too). Arguments are escaped by the renderer; no catalogue value is rendered as HTML; a rich-text link builds its `href` through `safeHref`.
- **RFC 9457 pipeline only.** Localisation is one step inside it; `docs/api-error-contract.md` is updated in the same PR (NFR26); a body that varies by language carries `Content-Language` and `Vary: Accept-Language`.
- **Stable machine contract.** A request with no `Accept-Language`, or none matching, is answered in `en` whatever the installation default; the `en` path stays byte-identical to today's.
- **Bounded contexts.** The language field belongs to `Iam/Preferences`; other contexts reach a recipient's language only through a `Shared` port. No domain event for a language change; no locale in a queued payload.
- **No locale in the URL.** Routes, `safeHref`, the proxy matcher, the Caddy patterns and `api/.route-manifest.json` are untouched (OQ-2 is open; the plan proceeds on its recommendation).
- **Unmigrated surfaces say so.** A surface with no catalogue yet declares English on its root with `<SurfaceLanguage lang="en">`, which the formatters read too; the story that migrates it deletes that declaration.
- **English is the source; no runtime fallback in the PWA.** The API answers a problem whose title has no translation in English, says so in `Content-Language` and logs a warning (decision by director under the owner's delegation); its gate is where a missing title fails. `en` catalogues define the key set, `es` mirrors them exactly, and a missing key is a red gate, never an English string on a Spanish page.
- **The ceiling only moves down.** From i18n-1 a PR that adds a rendered literal to `pwa/src` fails; the copy-language gate is replaced in that story, not deleted. Design: `catalogues-and-gates.md`.
- **Named steps stay reachable in both languages.** Copy naming a step ("use the sign-in page") is pinned per locale by a test asserting the named `href` or route.
- **No new person data, no new sink.** The cookie holds one of two tokens; the language column is erased with its row by the existing `PurgeUserPreferences`.
- **Frameworks stay in infrastructure.** `next-intl` under `pwa/src/context/shared/i18n/infrastructure` and the app layer; Symfony Translation behind a port in `Shared`; neither is imported from `Domain/`.

## Non-goals

- Right-to-left layout, or any language beyond `en` and `es`.
- Per-organisation language; a time-zone preference (the viewer's zone stays).
- Translating stored data: bank names, audit values, anything a person typed.
- Machine translation at runtime; a translation management platform; an in-app catalogue editor.
- Localised URLs or per-locale SEO of the landing page.
- Legal text: none exists in the tree, and its wording is the owner's when it appears.
- Dev-only surfaces (`dev-tools`, error gallery, `dev-throw`): they stay English and declare `lang="en"` on their root.

## Success signal

- A person sets Spanish on one device, signs in on another, and sees the back office, a rejected form, a failed request and the password-changed mail all in Spanish with Spanish date and number formats, while the log line for that failure reads exactly as it does today — and a PR that drops one Spanish key cannot go green.

## Assumptions

- Spanish is `es-ES` in wording and format; English formats stay `en-GB`, as the tree already chose.
- Spanish wording of security mails and error titles is product copy, not published legal text: drafted by the director, reviewed by the owner in the PR.
- PR #1416, the aggregate i18n-3 extends, is merged.
- `next-intl` 4.17.5 type-checks under TypeScript 6 and builds and serves under Turbopack on Next 16.4: proven in i18n-1 before any catalogue work.

## Open Questions

Each is the owner's. The plan proceeds on the recommendation; a different answer changes only the stories named.

Answered by the owner, 2026-12-24:

- **OQ-1 — Installation default language: (c).** Deploy-time `APP_DEFAULT_LOCALE` (`es` | `en`), shipped `es`. It applies only when neither the cookie nor `Accept-Language` names a supported language. Binds i18n-1, i18n-6.
- **OQ-3 — `language` on `UserPreferences`: yes.** A nullable state-oriented field on the existing aggregate beside the theme: one column, one `CHECK`, one enum, `null` = never chose, erased with the row. Binds i18n-3, i18n-6.

Open:

- **OQ-2 — URL strategy.** (a) no locale segment, cookie-resolved: nothing in routing, Caddy, the manifest or e2e paths changes; one URL serves two languages, so the landing page is not indexable per language and a shared link opens in the reader's language. (b) `/es`, `/en` prefixes: shareable and indexable; every `Routes` constant, `safeHref` call, proxy matcher, Caddy pattern and e2e path changes — an L story with security-review surface. **Recommendation: (a).** Affects i18n-1.
- **OQ-4 — Whose language a mail speaks.** (a) the recipient's stored language, else the installation default. (b) always the installation default: simpler; an English-speaking user of a Spanish installation gets Spanish security mail. (c) for invitations, the inviter picks. **Recommendation: (a) now, (c) later if needed.** Affects i18n-6.
- **OQ-5 — Who approves the Spanish domain glossary.** Only the docs dictionary page and `docs/product-roadmap.md` hold terms today. **Recommendation:** `glossary.md` in this folder holds the terms i18n-2 ships, sourced ones apart from proposals; the owner corrects it in that PR, later stories translate against it.
- **OQ-6 — Long-form pages** (roadmap, docs, about: about 670 of the measured copy sites, story i18n-11, size L). Translate, or keep English under `lang="en"` on their container. **Recommendation: translate, last;** cutting is safe.
