# ADR — User preferences: a person's appearance stored server-side

> **Status:** accepted · **Date:** 2026-12-24 · **Scope:** `api/src/Iam/Preferences`,
> `api/src/Shared/Privacy/Application` (the erasure seam), `pwa/src/context/shared/preferences`,
> `/backoffice/profile/settings`.
>
> **Authority.** D1, D2, D3 and D9 to D12 were taken by the director under the owner's delegation
> (2026-12-24) and the owner may override them. D4 to D8 are the implementer's.

## Context

The theme was a property of the browser: `next-themes` kept it in `localStorage` under
`erpify:theme`, so a person who chose dark on one device met light on the next. The settings page
was a placeholder. Neither a language (i18n is roadmap 0.6) nor a notification channel exists, so
neither has a preference to hold.

## Decisions

**D1 — State-oriented persistence.** A preference is a current snapshot; nobody asks what the theme
was last month. *Discarded:* event sourcing — a log of theme changes buys nothing and is one more
place a person's id outlives them.

**D2 — Its own aggregate, `UserPreferences`, in a new `Iam/Preferences` module.** It holds the
person by id (`private string $userId`, `Uuid::ensure()` at the edge), has no `#[ORM\ManyToOne]` to
`User` and imports nothing from `Iam/Identity`. One row per person, created by the first write.
*Discarded:* fields on `User` (it owns credentials and lifecycle, is loaded on every request and
locked by sign-in, lockout and erasure); a generic key/value table (untyped strings, and "which
preferences exist" becomes a query instead of a class); staying client-only (the defect).

**D3 — Theme only.** One field, one enum (`light`, `dark`, `system`), one behaviour
(`chooseTheme()`). No language and no notification field, because neither concept exists.

**D4 — No domain event.** Nothing consumes one, and an event whose `aggregate_id` leads to a person
may not reach a persisted transport (`api/.persistent-transport-policy`). *Discarded:* recording one
"for later" — the first consumer adds it together with its routing decision.

**D5 — A surrogate primary key plus a unique `user_id`.** `user_id` is a reference to a person:
declared with `#[PersonSubjectReference]`, classified in `api/.person-reference-policy`, listed by
a detective source. *Discarded:* `user_id` as the key — the registry's exemption is for the
subject's own row, and every aggregate here takes its identity from `AggregateRoot`.

**D6 — No foreign key to `identity_user`; a `CHECK` on `theme`.** The recorded premise that nothing
in the schema references `identity_user` stands. *Discarded:* a cascade (it deletes the row without
its owning use case running); a non-cascading key (the erasure would depend on the order another
module's table is emptied). The `CHECK` lists the enum's values and lives in the migration only —
DBAL does not introspect checks, so `db.diff` stays empty; a theme added to the enum needs a
migration widening it.

**D7 — Two own-user routes: `GET` and `PUT /api/v1/me/preferences`.** No id in path or body; the
person is the session's, so there is no cross-user surface and no permission to grant. The `PUT`
replaces the whole set, validates with `#[Assert\Choice]` over the enum, refuses unknown members,
answers `200` with the stored set and is idempotent. *Discarded:* carrying the theme in `GET /me` —
it saves a request that is not on the paint path, for a query on every `/me` and `Iam/Identity`
importing the module that depends on it. *Discarded:* an explicit `Cache-Control: no-store` — the
framework's `private, max-age=0, must-revalidate` already keeps a per-person answer out of shared
caches, and a theme is not a secret.

**D8 — The write is one statement, and it decides the stamp.**
`INSERT … ON CONFLICT (user_id) DO UPDATE`, so two first writes of one person cannot fail on the
unique key; `id` and `created_at` stay those of the first insert. `updated_at` moves only when the
stored theme changes, and never backwards (`GREATEST` with the write's instant), because the
instance may have been read before another writer changed the row. The saved instance is detached,
so no later flush writes it again. *Discarded:* ORM persist and catching the unique violation (it
closes the entity manager mid-request). **Not sealed, not `#[AuditedEntity]`:** a theme is not
personal data, and a theme change in a regulatory trail is noise; *discarded:* auditing it for
symmetry with other aggregates.

**D9 — "Never chose" is not "chose system".** A read answers `{ "theme": null }` for a person with
no row and creates none; `null` is an answer only, and a `PUT` carrying it is `422`. On a stored
value the server wins and the client applies it. On `null` the client keeps the theme the device
shows and, if that is an explicit `light` or `dark`, stores it once so the account adopts it; a
device following the system stores nothing, since that is what nothing stored already means. A
choice made on the page before the session arrives is stored the same way. *Discarded:* answering
`system` for no row — every existing person's device theme, and any choice made signed out, would
be overwritten at the first sign-in.

**D10 — Erasure through the `Shared/Privacy` seam, counted per holder.** `PurgeUserPreferences`
implements `PersonReferenceErasure` and deletes the row. The seam became a tagged collection
(`erpify.person_reference_erasure`) run by `ChainedPersonReferenceErasure`, and answers
`ErasedPersonReferences`: each implementer names itself (`documents`, `preferences`) and its count
stays apart. The operator's report prints the total and that breakdown, generated from the value, so
`Iam/Identity` lists no other module's contents. The evidence row keeps the **sum** under
`context_references_erased`: a per-holder map there needs a metadata shape whose keys are a closed
vocabulary owned by `Shared/Audit`, which would have to know every holder. *Discarded:* a bare
summed `int` (the Documents part could no longer be verified on its own); injecting
`PurgeUserPreferences` into the identity erasure beside the session and invitation purges.

**D11 — The erase/write race is accepted.** A `PUT` admitted before an erasure commits can insert a
row afterwards. The re-sweep (every five minutes for one hour) deletes it and the reconciler lists
it meanwhile. *Discarded:* locking the `identity_user` row on every theme write — a port lifted
into `Shared/Privacy` or SQL naming another module's table, for a colour theme. Recorded in
`PRODUCTION_SECURITY_CHECKLIST.md` §7; reopen if this aggregate holds anything more sensitive.

**D12 — In the PWA the write outlives the page.** `ThemePreferenceProvider` reads the stored theme
once per sign-in; a choice from any control goes through `useThemePreference()`, is applied at
once, then stored with `keepalive`, so a reload or a navigation right after the click does not
abort it. Writes leave one at a time and only the last of several is sent; a refused write restores
the last theme the server acknowledged, or the one shown before the first unacknowledged choice,
and raises a toast. `next-themes` still writes `erpify:theme`: its inline script paints from it
before any request answers. *Discarded:* removing the storage key (every load would paint the
default first); a write without `keepalive` (a toggle followed by a quick reload lost the choice).

## Consequences

- **Not delivered.** A language preference waits for the i18n module (roadmap 0.6); notification
  preferences wait for a notification channel (roadmap 3.2). Each is a field on this aggregate.
- On a device that never showed the stored theme, the cached one is painted first and the stored one
  replaces it one request after `/me`.
- `keepalive` asks the browser to finish the write; a browser that is killed, or offline, still
  loses it, and the next load restores the stored theme.
- A choice made signed out and followed by a sign-in on the same page replaces the stored theme.
- The eternal erasure evidence holds the sum of the per-holder counts, not the breakdown.
- A stored theme the client does not know is treated as a malformed answer and not applied, so a
  theme added to the API needs the migration (D6) and the client's `Theme` first.
