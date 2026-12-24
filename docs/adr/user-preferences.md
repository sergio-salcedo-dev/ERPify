# ADR — User preferences: a person's appearance stored server-side

> **Status:** accepted · **Date:** 2026-12-24 · **Scope:** `api/src/Iam/Preferences`,
> `pwa/src/context/shared/preferences`, `/backoffice/profile/settings`.
>
> **Authority.** D1, D2 and D3 are decisions the owner reserves (persistence strategy, aggregate
> boundary, scope). They were taken by the director under the owner's delegation on 2026-12-24 and
> the owner may override them. D4 to D8 are implementation decisions.

## Context

The theme was a property of the browser: `next-themes` kept it in `localStorage` under
`erpify:theme`, so a person who chose dark on one device met light on the next, and again after
clearing site data. `/backoffice/profile/settings` was a placeholder. Neither a language (the
translator is off; i18n is roadmap 0.6) nor a notification channel exists, so neither has a
preference to hold.

## Decisions

**D1 — State-oriented persistence, and no domain event.** A preference is a current snapshot;
nobody asks what the theme was last month, so its history is not the business.
*Discarded:* event sourcing — a log of theme changes buys nothing and would be one more place a
person's id outlives them. No `DomainEvent` is recorded either: nothing consumes one, and an event
whose `aggregate_id` leads to a person may not reach a persisted transport at all
(`api/.persistent-transport-policy`). The first real consumer adds the event with its routing
decision.

**D2 — Its own aggregate, `UserPreferences`, in a new `Iam/Preferences` module.** It holds the
person by id (`private string $userId`, UUID v7, `Uuid::ensure()` at the edge), has no
`#[ORM\ManyToOne]` to `User`, and imports nothing from `Iam/Identity`. One row per person, created
by the first write; no row means every preference is at its default, which is why
`UserPreferences::defaultsFor()` is the only constructor and reading never writes.
*Discarded:* fields on `User` — that aggregate owns credentials and lifecycle, is loaded on every
authenticated request and is locked by the sign-in, lockout and erasure paths; a theme change would
contend with all three and widen the row a credential review has to read.
*Discarded:* a generic key/value settings table — it trades a typed, validated column for strings
the database cannot check, and makes "which preferences exist" a query instead of a class.
*Discarded:* staying client-only — it is the defect.

**D3 — Theme only.** The aggregate has one field, one enum (`Theme`: `light`, `dark`, `system`,
default `system`) and one behaviour (`chooseTheme()`). A second preference is one field, one
validation and one resource member away. No language and no notification field exists, because
neither concept does; the settings page shows only what is real.

**D4 — A surrogate primary key plus a unique `user_id`, not `user_id` as the key.** Every aggregate
here takes its identity from `AggregateRoot`, and the registry's exemption from
`#[PersonSubjectReference]` is for the subject's own row, which this is not: `user_id` is a
reference to a person and is declared, classified (`api/.person-reference-policy`) and listed by a
detective source like every other one, while `id` is truthfully `non-person`.

**D5 — No foreign key to `identity_user`.** The recorded premise that nothing in the schema
references `identity_user` stands. A cascade would delete the row without the owning use case
running, which is the opposite of what the person-reference registry asserts (an owner that
*executes*), and a non-cascading key would make the identity erasure depend on the order in which
another module's table is emptied. The cost is that the database cannot refuse a row for a person
who no longer exists; the controls for that are the erasure, its re-sweep and the reconciler (D6).

**D6 — Erasure through the `Shared/Privacy` seam, which became a collection.**
`PurgeUserPreferences` implements `PersonReferenceErasure` and deletes the row (it describes
nothing but the person's choices, so nothing is left to scrub). Documents was the seam's only
implementer; with a second one the alias turned into a tagged collection
(`erpify.person_reference_erasure`) run by `ChainedPersonReferenceErasure`, so the identity erasure
and its re-sweep are unchanged and import neither context. The count they record is now a sum over
contexts, hence `context_references_erased` (formerly `document_references_anonymised`).
`DbalUserPreferencesPersonReferences` is the detective half.
*Discarded:* injecting `PurgeUserPreferences` into `FulfilIdentityErasure` beside the session and
invitation purges — it works inside one context, and it is one more allowlisted import and one
more constructor argument in two use cases for every module that comes to hold a person's id.

**D7 — Two routes, own-user only: `GET` and `PUT /api/v1/me/preferences`.** No id is in the path
or the body; the person is the session's, read through `ActorContextFactory`, so there is no
cross-user surface and no permission to grant. The `PUT` replaces the whole set (every preference
required), validates the theme with `#[Assert\Choice]` over the domain enum, refuses unknown
members, answers `200` with the stored set and is idempotent: an identical write leaves the row
byte for byte. The write is one `INSERT … ON CONFLICT (user_id) DO UPDATE`, so two first writes of
one person cannot fail on the unique key. Both are `ordinary` in `api/.credential-proof-policy`,
protected like the other self-service writes (same-site session cookie, JSON-only body), and their
answers carry the framework's `private, max-age=0, must-revalidate`.
*Discarded:* carrying the theme in `GET /me`. It would save one request per sign-in, and costs a
query on every `/me` and an import from `Iam/Identity` into the module that depends on it — the
dependency pointing the wrong way. The saved request is not on the paint path (D8), so it buys no
visible speed.

**D8 — In the PWA the server is the source of truth and `localStorage` is only the paint cache.**
`ThemePreferenceProvider` (inside the theme and auth providers) reads the stored theme once per
sign-in and applies it through `next-themes`; a choice — from the settings page or the shell's
toggle, both through `useThemePreference()` — is applied at once, then stored; a refused write
restores the last theme the server acknowledged and raises a toast. Writes leave one at a time and
only the last of several quick choices is sent. Nobody signed in means no request. `next-themes`
still writes `erpify:theme`, because its inline script is what paints the right theme before any
request has answered; a theme is neither a secret nor personal data.
*Discarded:* removing the storage key — every load would paint the default first.

**Not sealed, not audited.** A theme is not personal data to encrypt. `UserPreferences` is not an
`#[AuditedEntity]`: a theme change in a regulatory trail is noise, and the row is erased with the
person either way.

## Consequences

- **Not delivered, and where it will be picked up.** A language preference waits for the i18n
  module (roadmap 0.6); notification preferences wait for a notification channel (roadmap 3.2).
  Each is a field on this aggregate when its concept exists.
- On a device that has never been used, or after a change made elsewhere, the cached theme is
  painted first and the stored one replaces it when the read answers, one request after `/me`.
- A choice is stored after it is applied, so a page closed or reloaded before the write answers can
  lose it: the next load paints the cached choice and then restores the stored one.
- A request already admitted when its person is erased can still write a row after the erasure
  committed. The erasure's re-sweep deletes it, and the reconciler reports it until then.
- A stored theme this client does not know is treated as a malformed answer and not applied, so a
  theme added to the API needs the client's `Theme` to learn it first.
