# ADR — User preferences: a person's appearance and language stored server-side

> **Status:** accepted · **Date:** 2026-12-24, language 2026-12-25 · **Scope:** `api/src/Iam/Preferences`,
> `api/src/Shared/Privacy/Application` (the erasure seam), `pwa/src/context/shared/preferences`,
> `/backoffice/profile/settings`.
>
> **Authority.** D1, D2, D3 and D9 to D12 were taken by the director under the owner's delegation
> (2026-12-24) and the owner may override them. D4 to D8 are the implementer's. That the language is a
> field here is the owner's (2026-12-24). D13 to D15, and the amendments of D3, D9 and D11 for the language:
> 2026-12-25 (decision by director under the owner's delegation).

## Context

The theme was a property of the browser: `next-themes` kept it in `localStorage` under
`erpify:theme`, so a person who chose dark on one device met light on the next. The settings page
was a placeholder. The language had the same defect in a cookie ([`i18n.md`](i18n.md) D5, D10), which
Safari also expires after seven days. No notification channel exists, so it has no preference to hold.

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

**D3 — A theme and a language.** Each is one nullable field, one enum (`light`, `dark`, `system`; `en`,
`es`) and one behaviour (`chooseTheme()`, `chooseLanguage()`). The theme is nullable for the language's
sake: a row created by choosing a language must not hold a theme nobody chose (D9). No notification
field, because the concept does not exist. The language's enum is `Shared/I18n`'s `Locale`, the set the whole
API speaks (decision by director under the owner's delegation, 2026-12-25). *Discarded:* an enum of this module's own with the same two values: the
adapter that answers `RecipientLocale` would translate one into the other, and a language added to one would be missing from
the other. The cost: adding a language to the application widens this column's `CHECK` (D6) in the same change.

**D4 — No domain event.** Nothing consumes one, and an event whose `aggregate_id` leads to a person
may not reach a persisted transport (`api/.persistent-transport-policy`). *Discarded:* recording one
"for later" — the first consumer adds it together with its routing decision.

**D5 — A surrogate primary key plus a unique `user_id`.** `user_id` is a reference to a person:
declared with `#[PersonSubjectReference]`, classified in `api/.person-reference-policy`, listed by
a detective source. *Discarded:* `user_id` as the key — the registry's exemption is for the
subject's own row, and every aggregate here takes its identity from `AggregateRoot`.

**D6 — No foreign key to `identity_user`; a `CHECK` on `theme` and one on `language`.** The recorded premise that nothing
in the schema references `identity_user` stands. *Discarded:* a cascade (it deletes the row without
its owning use case running); a non-cascading key (the erasure would depend on the order another
module's table is emptied). Each `CHECK` lists its enum's values and lives in the migration only —
DBAL does not introspect checks, so `db.diff` stays empty; a value added to an enum needs a
migration widening its check.

**D7 — Two own-user routes: `GET` and `PUT /api/v1/me/preferences`.** No id in path or body; the
person is the session's, so there is no cross-user surface and no permission to grant. The `PUT`
stores the preferences its body names (D13), validates with `#[Assert\Choice]` over each enum, refuses
unknown members, answers `200` with the stored set and is idempotent. *Discarded:* carrying the theme in `GET /me` —
it saves a request that is not on the paint path, for a query on every `/me` and `Iam/Identity`
importing the module that depends on it. *Discarded:* an explicit `Cache-Control: no-store` — the
framework's `private, max-age=0, must-revalidate` already keeps a per-person answer out of shared
caches, and neither preference is a secret.

**D8 — The write is one statement, and it decides the stamp.**
`INSERT … ON CONFLICT (user_id) DO UPDATE`, so two first writes of one person cannot fail on the
unique key; `id` and `created_at` stay those of the first insert. `updated_at` moves only when the
stored set changes, and never backwards (`GREATEST` with the write's instant), because the
instance may have been read before another writer changed the row. The statement returns the row it left, so the answer is what is stored and not what
one request believed. *Discarded:* ORM persist and catching the unique violation (it
closes the entity manager mid-request). **Not sealed, not `#[AuditedEntity]`:** neither value is
sensitive, and a theme or language change in a regulatory trail is noise; *discarded:* auditing it for
symmetry with other aggregates.

**D9 — "Never chose" is not "chose system".** A read answers `null` for each preference the person never
chose, and creates no row; `null` is an answer only, and a `PUT` carrying it is `422`. On a stored value
the server wins and the client applies it. On `null` the client keeps the theme the device shows and, if
that is an explicit `light` or `dark` picked there with nobody signed in, stores it once so the account
adopts it. A theme another account left in the browser is shown and not adopted: the marker of D14, one
per preference, tells them apart. A device following the system stores nothing, since that is what
nothing stored already means. A choice made on the page before the session arrives is stored the same
way. *Discarded:* answering `system` for no row — any choice made signed out would be overwritten at the
first sign-in.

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

**D11 — The erase/write race is left open by design; its residual is not accepted yet.** A `PUT` admitted before an erasure commits can insert a row
afterwards. The re-sweep (every five minutes for one hour) deletes it and the reconciler lists it
meanwhile. *Discarded:* locking the `identity_user` row on every theme write — a port lifted into
`Shared/Privacy` or SQL naming another module's table, for a colour theme. Recorded in
`PRODUCTION_SECURITY_CHECKLIST.md` §7, where accepting it is the owner's and nobody has; reopen if this aggregate holds anything more sensitive than a
theme. Extended to the language, 2026-12-25 (decision by director under the owner's delegation): the same
`user_id` for the same five minutes, in a row that still holds only display choices.

**D12 — In the PWA the write outlives the page.** `UserPreferencesProvider` reads the stored set
once per sign-in, for both preferences; a theme from any control goes through `useThemePreference()`, is applied at
once, then stored with `keepalive`, so a reload or a navigation right after the click does not
abort it. Writes leave one at a time and only the last of several is sent; a refused write restores
the last theme the server acknowledged, or the one shown before the first unacknowledged choice,
and raises a toast. `next-themes` still writes `erpify:theme`: its inline script paints from it
before any request answers. *Discarded:* removing the storage key (every load would paint the
default first); a write without `keepalive` (a toggle followed by a quick reload lost the choice).

**D13 — A write names what was chosen and leaves the rest alone.** Two controls on two devices each know
one choice, so a member the body leaves out keeps its stored value, in the same single statement
(`COALESCE` per column): a theme write cannot erase a language, nor the reverse, whatever their order. At
least one member is required (a set nobody chose anything in is never stored), and an explicit `null` is
`422` like any unknown value, so there is no way back to "never chosen". *Discarded:* requiring the whole
set — a tab opened an hour ago would send back the other preference as it was then; `PATCH` or one route
per preference — it renames or multiplies a published route for the same statement.

**D14 — At sign-in a stored language wins, and an adopted one must be the person's.** The stored language
rewrites the cookie and, if the page is in the other one, asks for one refresh; `LocaleTabSync` asks
again only if a navigation dropped it. With nothing stored, the cookie's language is stored only if it
was picked on this browser with nobody signed in. A marker in `localStorage`
(`erpify:language-unclaimed`, naming nobody) says so, and goes the moment a signed-in person takes the
choice, before the write that stores it: a write that fails or is still running never leaves the choice
for whoever signs in next, and it is not tried again. Without the marker, a person who never chose would
inherit into their account the language the previous one left in the browser. A language picked on the
sign-in page just before signing in is newer than the stored one: it is stored and wins, as the theme
does, while the browser still holds it; one chosen later in another tab replaces it. An answer that
arrives after a newer choice, here or in another tab, or after the person changed, is dropped.
*Discarded:* clearing the cookie at sign-out (the next page would change language under the reader);
keeping the owner's id beside the cookie (a person's id in a store no erasure reaches).

**D15 — A language that could not be stored stays on the page, and the person is told.** The page is
already in it and the cookie holds it. A toast says that the account does not have it and that it may
change back. An expired session is the one refusal that is not told (Consequences). *Discarded:*
restoring the previous language, as the theme does — it would refresh the page a second time, under
somebody reading it, to undo what they asked for; and storing it again later without being asked, which
could undo a newer choice made on another device.

## Consequences

- **Not delivered.** Notification preferences wait for a notification channel (roadmap 3.2): a field on
  this aggregate.
- A browser new to a person paints its own language first and the stored one replaces it after `/me` and
  one more request. What was typed and the focus survive, because the refresh keeps the page mounted; no
  sentence announces it, since nobody pressed anything.
- Rolling back the migration deletes the rows that hold only a language, and the language of the others.
- On a device that never showed the stored theme, the cached one is painted first and the stored one
  replaces it one request after `/me`.
- `keepalive` asks the browser to finish the write; a browser that is killed, or offline, still
  loses it, and the next load restores the stored theme.
- A theme or language chosen signed out and followed by a sign-in on the same page replaces the stored one.
- A language write that failed is not retried: the stored one is back at the next page load.
- A page reloaded while a write is still running can show the stored language again until the next load: the
  read may answer before the write does.
- A language or theme chosen on a session that has already expired is not stored, and nobody is told: the
  401 closes the session and the page moves to the sign-in form. Accepted. *Declined:* a note in
  `sessionStorage` to store it after the next sign-in, because that one may be somebody else's.
- Two quick choices followed by leaving the page may store only the first: the second waits for the first
  write to end, and only a write already sent outlives the page.
- The eternal erasure evidence holds the sum of the per-holder counts, not the breakdown.
- A stored value the client does not know makes the whole answer malformed and neither preference is
  applied, so a value added to the API needs the migration (D6) and the client's enum first.
