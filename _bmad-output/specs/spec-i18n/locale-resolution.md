# Locale resolution, end to end

Supported: `en`, `es`. Formatting locale by fixed map: `en` → `en-GB`, `es` → `es-ES`. Time zone: the viewer's.

## PWA page request (SSR and first paint)

Resolved once per request on the server, in this order; the first allowlisted answer wins:

1. Cookie `erpify-locale` (`SameSite=Lax; Secure; Path=/; Max-Age=1y`, not `HttpOnly` — the switcher writes it).
2. `Accept-Language`, negotiated against the allowlist.
3. Installation default: `APP_DEFAULT_LOCALE`, `es` unless set to `en`.

The result feeds `<html lang>`, the server-rendered messages and the client provider, so server and client agree and
nothing flashes. *Discarded:* `localStorage` (invisible to SSR); reading the stored preference during SSR (the PWA
server makes no session-authenticated call today, and the first paint would wait on the API).

## Switching

The switcher writes the cookie and refreshes the route. Signed in, it also stores the preference through
`PUT /api/v1/me/preferences`, naming the language alone, with the write discipline the theme uses (`keepalive`, last
write wins) except for a refused write: the page and the cookie stay in the chosen language and a toast says the
account does not have it (`docs/adr/user-preferences.md` D15).

## Sign-in reconciliation

| Stored language | Cookie | Result |
|---|---|---|
| `es` or `en` | anything | stored wins: cookie rewritten, route refreshed if it is in the other language |
| anything | picked on this page just before signing in, and still held | the pick is stored and wins |
| `null` | set through the switcher, signed out | cookie's language stored once |
| `null` | left by another account | nothing stored |
| `null` | absent or only negotiated | nothing stored |

`null` means "never chose", never "chose the default" (`docs/adr/user-preferences.md` D9).

## API request

`Accept-Language` negotiated against the allowlist; no header or no match → `en`. The PWA's HTTP client sets the
header to the active locale on every request. The stored preference is not read per request.

*Discarded — the PWA translating errors from `type` + params:* it duplicates ~111 titles and 37 constraint messages
into a second deployable behind a cross-deployable parity gate, needs rule parameters added to the wire for every
violation, and leaves every non-PWA client English-only. RFC 9457 names proactive negotiation as how a `title` varies.

What the PWA still owns: its three client-minted types (`network-error`, `request-timeout`,
`malformed-response-envelope`) and every label or action it picks by `problem.type`.

## Mail (worker, console, request alike)

Resolved at send time from the recipient through a `Shared` port (`RecipientLocale`, by person id) implemented in
`Iam/Preferences`:

1. The recipient's stored language.
2. Installation default — also for a recipient with no account (invitation) and for an operational address
   (bank-changed notification).

Never taken from the triggering request, never carried in an event or a message payload. A lookup that fails uses the
installation default; the mail is sent. One phrase missing in the recipient's language sends the whole mail in the other one, with a warning.

## Where translation happens

| Rendered text | Translated at | Stays English |
|---|---|---|
| Problem `title`, `violations[].message` (a problem with a `detail` is answered whole in English, (decision by director under the owner's delegation)) | the step that renders `ProblemDetails` | the thrown exception, the per-error log line, Sentry |
| Mail subject and bodies | the sender, before `RedactingMailer` | `MailDeliveryFailed` diagnostics |
| PWA copy, route titles, formats | the component / `generateMetadata` | `data-testid`, dev-only surfaces |
