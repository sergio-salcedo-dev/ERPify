import type { ProblemViolation } from "@/context/shared/error/domain/ProblemDetails";

/**
 * The `ProblemDetails.type` discriminators the accept-invitation adapter routes
 * on. A dead token (used, revoked, expired, already-accepted, non-existent) all
 * collapse to the single `invalid-token` type — the type, never the status
 * alone, decides the outcome, so a 400 that is not `invalid-token` is not
 * mistaken for a dead link.
 */
export const AcceptInvitationProblemType = {
  INVALID_TOKEN: "invalid-token",
  VALIDATION_FAILED: "validation-failed",
  EXISTING_ACCOUNT: "invitation-for-existing-account",
  INVALID_CURRENT_PASSWORD: "invalid-current-password",
  INVALID_CODE: "invalid-second-factor-code",
  RATE_LIMITED: "rate-limited",
  ALREADY_MEMBER: "user-already-member",
} as const;
export type AcceptInvitationProblemType =
  (typeof AcceptInvitationProblemType)[keyof typeof AcceptInvitationProblemType];

/**
 * The kinds of an {@link AcceptInvitationOutcome}. Named constants keep the
 * discriminant grep-able and out of magic strings at both the adapter and the
 * screen.
 */
export const AcceptInvitationOutcomeKind = {
  ACCEPTED: "accepted",
  ACCEPTED_WITHOUT_ACCESS: "accepted-without-access",
  INVALID_LINK: "invalid-link",
  VALIDATION_ERROR: "validation-error",
  EXISTING_ACCOUNT: "existing-account",
  CREDENTIAL_REFUSED: "wrong-password",
  CODE_NEEDED: "code-needed",
  RATE_LIMITED: "rate-limited",
  ALREADY_MEMBER: "already-member",
} as const;
export type AcceptInvitationOutcomeKind =
  (typeof AcceptInvitationOutcomeKind)[keyof typeof AcceptInvitationOutcomeKind];

/**
 * The typed result of accepting an invitation, mapped from the HTTP response by
 * the adapter so the UI never inspects a status code.
 *
 *  - `accepted` — 204; the httpOnly session cookie is set server-side.
 *  - `accepted-without-access` — the account is active and the link spent, and no
 *    session was opened: an administrator suspended the person in between.
 *  - `invalid-link` — the token is dead; the screen shows the neutral access
 *    wall. Deliberately indistinguishable across every dead-token reason.
 *  - `validation-error` — the password failed the server policy (422); the
 *    per-field violations surface on the form.
 *  - `existing-account` — the address has an account: a new password is refused,
 *    and the person is asked for the one they have. Only whoever holds the link is
 *    told, never the organization that invited.
 *  - `wrong-password` — not the password of that account.
 *  - `code-needed` — the password is right and the account has two-step
 *    verification on: no code was sent, or the one sent was refused.
 *  - `rate-limited` — too many attempts, with this link or at that account; the link is as good as it was.
 *  - `already-member` — the person belongs to the organization since the link was sent; nothing was written.
 *
 * Any other HTTP error (origin/CSRF rejection, transport fault) is NOT an accept
 * outcome and propagates so the form shows a generic, retryable error.
 */
export type AcceptInvitationOutcome =
  | { kind: typeof AcceptInvitationOutcomeKind.ACCEPTED }
  | { kind: typeof AcceptInvitationOutcomeKind.ACCEPTED_WITHOUT_ACCESS }
  | { kind: typeof AcceptInvitationOutcomeKind.INVALID_LINK }
  | {
      kind: typeof AcceptInvitationOutcomeKind.VALIDATION_ERROR;
      violations: ProblemViolation[];
    }
  | { kind: typeof AcceptInvitationOutcomeKind.EXISTING_ACCOUNT }
  | { kind: typeof AcceptInvitationOutcomeKind.CREDENTIAL_REFUSED }
  | { kind: typeof AcceptInvitationOutcomeKind.CODE_NEEDED }
  | { kind: typeof AcceptInvitationOutcomeKind.RATE_LIMITED }
  | { kind: typeof AcceptInvitationOutcomeKind.ALREADY_MEMBER };
