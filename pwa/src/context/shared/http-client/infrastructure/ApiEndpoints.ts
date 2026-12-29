/**
 * Centralised registry of every Symfony HTTP API path consumed by the PWA.
 *
 * The Symfony backend mounts attribute routes under `/api/v1` (see
 * `api/config/routes.yaml` and the `#[Route]` attributes in
 * `api/src/<Context>/<Bounded-context>/Infrastructure/Controller/`). The
 * paths defined here MUST match the backend exactly — keep this file in
 * lock-step with `routes.yaml` and the controller attributes.
 *
 * Always go through `API_ENDPOINTS.*` from services / hooks / repositories
 * that perform `fetch` / HTTP calls. Never hand-write
 * `"/api/v1/backoffice/banks"` (or similar) in a feature module — typos
 * become 404s only at runtime.
 *
 * Adding a new module (e.g. Projects, Inventory, Auth) — add a new branch
 * under the matching prefix; the `as const` assertion keeps every path
 * literal-typed at the call site.
 */

const API_PREFIX_V1 = "/api/v1" as const;

const BACKOFFICE_PREFIX = `${API_PREFIX_V1}/backoffice` as const;
const FRONTOFFICE_PREFIX = API_PREFIX_V1;

function bankPath(id: string): string {
  return `${BACKOFFICE_PREFIX}/banks/${encodeURIComponent(id)}`;
}

function bankLogoPath(id: string): string {
  return `${bankPath(id)}/logo`;
}

function bankAccountsPath(bankId: string): string {
  return `${BACKOFFICE_PREFIX}/banks/${encodeURIComponent(bankId)}/accounts`;
}

function bankAccountPath(id: string): string {
  return `${BACKOFFICE_PREFIX}/bank-accounts/${encodeURIComponent(id)}`;
}

function userPath(id: string): string {
  return `${BACKOFFICE_PREFIX}/users/${encodeURIComponent(id)}`;
}

function userAvatarPath(id: string): string {
  return `${userPath(id)}/avatar`;
}

export const API_ENDPOINTS = {
  BACKOFFICE: {
    HEALTH: `${BACKOFFICE_PREFIX}/health`,
    HEALTH_DATABASE: `${BACKOFFICE_PREFIX}/health/database`,
    // Session sign-in — Symfony route name `identity_login` (204 on success).
    LOGIN: `${BACKOFFICE_PREFIX}/login`,
    // Request a password-reset link — uniform 202 for every case (existing,
    // unknown, any account state), so the response never reveals whether the
    // address matches an account. Same-origin only; no CSRF token.
    FORGOT_PASSWORD: `${BACKOFFICE_PREFIX}/forgot-password`,
    // Reset the password with the emailed token (204 on success, httpOnly session
    // cookie). Dead token → 400 `invalid-token`; suspended/forbidden → 403.
    RESET_PASSWORD: `${BACKOFFICE_PREFIX}/reset-password`,
    // Redeem a recovery secret the user types in (204 on success, httpOnly session cookie).
    // Every way the presentation can die — malformed, unknown, expired, already spent, budget
    // exhausted — answers the one opaque 400 `invalid-token`, so the client has nothing finer
    // to branch on; a non-active account answers 403. Needs an `X-CSRF-Token` header, like the
    // other two unauthenticated credential endpoints.
    RECOVERY_REDEEM: `${BACKOFFICE_PREFIX}/recovery/redeem`,
    INVITATIONS: {
      // Accept an invitation: set the credential, activate the account (204 on
      // success, httpOnly session cookie). Dead token → 400 `invalid-token`.
      ACCEPT: `${BACKOFFICE_PREFIX}/invitations/accept`,
      // Create an invitation (the alta): ADMIN-only (`users.invite`). 201 with an
      // empty body on success — the console refreshes the register to show the new
      // INVITED row; the accept token never leaves the email.
      CREATE: `${BACKOFFICE_PREFIX}/invitations`,
    },
    BANKS: {
      LIST: `${BACKOFFICE_PREFIX}/banks`,
      COUNT: `${BACKOFFICE_PREFIX}/banks/count`,
      CREATE: `${BACKOFFICE_PREFIX}/banks`,
      DETAILS: bankPath,
      UPDATE: bankPath,
      DELETE: bankPath,
      // The consumer-owned image write routes: one path, two keys, one verb each. Called through
      // the `ImageUploader` port (`upload` / `remove`), not an `HttpClient` verb.
      LOGO_SET: bankLogoPath,
      LOGO_REMOVE: bankLogoPath,
      ACCOUNTS: bankAccountsPath,
      REALTIME_AUTHORIZE: `${BACKOFFICE_PREFIX}/banks/realtime/authorize`,
    },
    BANK_ACCOUNTS: {
      LIST: `${BACKOFFICE_PREFIX}/bank-accounts`,
      CREATE: `${BACKOFFICE_PREFIX}/bank-accounts`,
      DETAILS: bankAccountPath,
      UPDATE: bankAccountPath,
      DELETE: bankAccountPath,
      CHANGE_STATUS: (id: string): string => `${bankAccountPath(id)}/status`,
      REALTIME_AUTHORIZE: `${BACKOFFICE_PREFIX}/bank-accounts/realtime/authorize`,
      // Exact-match lookup by IBAN — POST body, never a query-string parameter, so the
      // value (financial PII) is never written to an access log. See issue #426.
      IBAN_LOOKUP: `${BACKOFFICE_PREFIX}/bank-accounts/iban-lookup`,
      // The account's evidence: one path, two operations, two keys. The attach carries ids only (the
      // bytes travel through `DOCUMENTS.UPLOAD_*` first); both answer `Cache-Control: no-store`.
      EVIDENCE_LIST: (id: string): string => `${bankAccountPath(id)}/evidence`,
      EVIDENCE_ATTACH: (id: string): string => `${bankAccountPath(id)}/evidence`,
    },
    USERS: {
      LIST: `${BACKOFFICE_PREFIX}/users`,
      DETAILS: userPath,
      CHANGE_STATUS: (id: string): string => `${userPath(id)}/status`,
      CHANGE_ROLES: (id: string): string => `${userPath(id)}/roles`,
      // Revoke the pending invitation(s) of an identity — a DELETE keyed by user id (204, no body). Keyed by
      // the user because the console never learns an invitation id: the register publishes identities, and the
      // API resolves every still-pending invitation of that user, withdrawing the identity to REVOKED in the
      // same transaction. Nothing revocable → 404.
      REVOKE_INVITATION: (id: string): string => `${userPath(id)}/invitation`,
      // Re-send the pending invitation(s) of an identity with a fresh link — a bodyless POST keyed by user id
      // (204, no body: the accept token leaves only in the email). The previous link dies with it. Nothing
      // resendable → 404; a link minted but whose email the mailer refused → 503 `invitation-email-not-sent`.
      RESEND_INVITATION: (id: string): string => `${userPath(id)}/invitation/resend`,
      // GDPR erasure — a POST carrying the caller's `currentPassword` (204, no body). A verb and path of its
      // own, like the document erasure, because the shared HTTP client sends no body with a `DELETE`.
      ERASE: (id: string): string => `${userPath(id)}/erase`,
      // Take the person out of the caller's organization (204, no body), with the same proof in the body. The answer
      // does not say whether the account went too.
      REMOVE: (id: string): string => `${userPath(id)}/remove`,
      // Reset another identity's second factor (204): the caller's `currentPassword` (and own `code` when the caller
      // holds a factor) in the body, plus `confirmLockedFactor: true` when the target's factor is hard-locked.
      RESET_SECOND_FACTOR: (id: string): string => `${userPath(id)}/second-factor/reset`,
      // The avatar: one path, three keys, one verb each. The owner's own session writes it through the
      // `ImageUploader` port (`upload` / `remove`); `AVATAR_READ` is the owner-scoped read an `<img>` loads,
      // answering 404 when none is held. No image id exists on the client: this path is the only address.
      AVATAR_SET: userAvatarPath,
      AVATAR_REMOVE: userAvatarPath,
      AVATAR_READ: userAvatarPath,
    },
    AUDIT: {
      TIMELINE: `${BACKOFFICE_PREFIX}/audit/timeline`,
      TIMELINE_EXPORT: `${BACKOFFICE_PREFIX}/audit/timeline/export`,
      EVENT_DETAIL: (id: string): string =>
        `${BACKOFFICE_PREFIX}/audit/events/${encodeURIComponent(id)}`,
    },
  },
  FRONTOFFICE: {
    HEALTH: `${FRONTOFFICE_PREFIX}/health`,
    DEV: {
      FRANKENPHP_HOT_RELOAD: `${FRONTOFFICE_PREFIX}/dev/frankenphp-hot-reload`,
    },
  },
  // The caller's organization. Neither path takes an id: the API resolves the organization from the session's
  // membership.
  ORGANIZATION: {
    PROFILE: `${API_PREFIX_V1}/organization`,
    // Keyset list of the organization's members (`{userId, email, status, roles, joinedAt}`), gated by
    // `users.read`. It publishes no filter and one sort, the join date. A page may hold fewer rows than
    // `limit` while a next page exists: a membership whose identity is gone is left out.
    MEMBERS: `${API_PREFIX_V1}/organization/members`,
  },
  // Stored images, read through one route for every consumer (bank logo, user avatar).
  // The write routes belong to each consumer's own resource and are passed in by the consumer;
  // none is declared here.
  IMAGES: {
    GET: (imageId: string): string => `${API_PREFIX_V1}/images/${encodeURIComponent(imageId)}`,
  },
  // Documents: the two-step evidence upload (declare, then the raw body), the audited read of a
  // `ready` original, the audited view of one of its first pages as an image, and the erasure (POST with a reason and the caller's current password in the
  // body, never the query). Mounted at the v1 root. The PUT carries the original filename in its
  // query, appended by the caller: the path here is what the redaction patterns match.
  DOCUMENTS: {
    UPLOAD_DECLARE: `${API_PREFIX_V1}/documents/uploads`,
    UPLOAD_CONTENT: (uploadId: string): string =>
      `${API_PREFIX_V1}/documents/uploads/${encodeURIComponent(uploadId)}/content`,
    CONTENT: (documentId: string): string =>
      `${API_PREFIX_V1}/documents/${encodeURIComponent(documentId)}/content`,
    // `page` is a number the caller has already held to 1..10 (`documentPreviewUrl`).
    PREVIEW: (documentId: string, page: number): string =>
      `${API_PREFIX_V1}/documents/${encodeURIComponent(documentId)}/preview/${page}`,
    ERASE: (documentId: string): string =>
      `${API_PREFIX_V1}/documents/${encodeURIComponent(documentId)}/erase`,
  },
  // Identity / session subsystem — mounted at the v1 root (not under a portal
  // prefix): the signed-in user reads their own identity and session registry.
  IDENTITY: {
    ME: `${API_PREFIX_V1}/me`,
    // Self-service credential change (204 on success). Verifies the current password,
    // so it needs no CSRF token beyond the same-origin session cookie. A wrong current
    // password answers 403 `invalid-current-password` — never 401, which the transport
    // would read as an expired session and bounce to the login page.
    CHANGE_PASSWORD: `${API_PREFIX_V1}/me/password`,
    // The account's standby recovery credential, read (200). One path, two operations, two keys —
    // the same shape `BANKS.LIST`/`BANKS.CREATE` use, and a contract rather than taste: the verb is
    // the fact that says which of these DESTROYS nothing and which mints a ten-year credential, and
    // the key is what `api-endpoint-contract` identifies an operation by. One key serving both
    // leaves that gate unable to tell a swapped pair from a correct one.
    RECOVERY_SECRET: `${API_PREFIX_V1}/me/recovery-secret`,
    // Mint it (201 — the plaintext is in that body and in no later one).
    RECOVERY_SECRET_MINT: `${API_PREFIX_V1}/me/recovery-secret`,
    // Destroy the account's recovery credential (204). Both writes prove ownership with the
    // current password, so a stolen session on its own can neither create this account's way
    // back in nor destroy it; that proof is also why neither needs a CSRF token beyond the
    // same-origin session cookie, and both answer 403 `invalid-current-password` rather than
    // a 401 the transport would read as an expired session. The revoke is a POST on a
    // path of its own because the proof travels in a body, and the shared `HttpClient` port's
    // `delete` carries none.
    RECOVERY_SECRET_REVOKE: `${API_PREFIX_V1}/me/recovery-secret/revoke`,
    // The signed-in identity's own second factor. Every route answers a refusal by problem `type`; the two that
    // return a credential (the enrolment's secret, the recovery codes) mark it `Cache-Control: no-store`.
    // Start (or restart) an authenticator enrolment behind the password: 201 with the secret, once.
    SECOND_FACTOR_ENROL: `${API_PREFIX_V1}/me/second-factor/totp`,
    // Enable it with a code from the authenticator: 200 with the ten recovery codes, once. Every other session of
    // the identity is ended and this device signed back in.
    SECOND_FACTOR_CONFIRM: `${API_PREFIX_V1}/me/second-factor/totp/confirm`,
    // Issue a fresh set of recovery codes behind the password and a code: 201, the earlier codes stop working.
    SECOND_FACTOR_RECOVERY_CODES: `${API_PREFIX_V1}/me/second-factor/recovery-codes`,
    // Turn the factor off behind the password and a code (an app code or a recovery code): 204.
    SECOND_FACTOR_DISABLE: `${API_PREFIX_V1}/me/second-factor/totp/disable`,
    // The signed-in person's own preferences (theme, language): read, and stored by the PUT, which keeps a
    // preference the body leaves out and answers 200 with what the server now holds. One path, one key per verb.
    PREFERENCES: `${API_PREFIX_V1}/me/preferences`,
    PREFERENCES_SAVE: `${API_PREFIX_V1}/me/preferences`,
    SESSIONS: `${API_PREFIX_V1}/sessions`,
    SESSIONS_REVOKE_OTHERS: `${API_PREFIX_V1}/sessions/revoke-others`,
    SESSIONS_REVOKE_CURRENT: `${API_PREFIX_V1}/sessions/revoke-current`,
    // Go on in another of the caller's organizations, named by one of the memberships `/me` lists: 204 with a new
    // cookie, 404 `membership-not-found` for any other id. The page has to be loaded again after it: every request
    // it makes with the tag of the session left behind is refused. Whoever calls it sends it through
    // `oneSessionChangeAtATime()`, so a sign-out pressed meanwhile waits for it, and marks the credential as replaced
    // (`markCredentialReplaced()`), so a tab with a request in flight takes its 401 for what it is.
    SWITCH_ORGANIZATION: `${API_PREFIX_V1}/sessions/switch-organization`,
  },
} as const;

export type ApiEndpoints = typeof API_ENDPOINTS;
