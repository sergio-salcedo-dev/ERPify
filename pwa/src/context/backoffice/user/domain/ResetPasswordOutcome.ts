import type { ProblemViolation } from "@/context/shared/error/domain/ProblemDetails";

/**
 * The `ProblemDetails.type` discriminators the reset-password adapter routes on.
 * A dead token (used, expired, unknown) collapses to the single `invalid-token`
 * type. `account-suspended` and `account-deactivated` are the two specific 403
 * types that each map to an access wall; a generic `forbidden` 403 (an origin or
 * CSRF rejection) is not a reset outcome and is rethrown. The type, never the
 * status alone, decides the outcome — two 403s carry different meaning.
 */
export const ResetPasswordProblemType = {
  INVALID_TOKEN: "invalid-token",
  SECOND_FACTOR_REQUIRED: "second-factor-required",
  /** The uniform refusal of a code: byte for byte a wrong credential's. */
  UNAUTHENTICATED: "unauthenticated",
  RATE_LIMITED: "rate-limited",
  ACCOUNT_SUSPENDED: "account-suspended",
  ACCOUNT_DEACTIVATED: "account-deactivated",
  VALIDATION_FAILED: "validation-failed",
} as const;
export type ResetPasswordProblemType =
  (typeof ResetPasswordProblemType)[keyof typeof ResetPasswordProblemType];

/**
 * The kinds of a {@link ResetPasswordOutcome}. Named constants keep the
 * discriminant grep-able and out of magic strings at both the adapter and the
 * screen.
 */
export const ResetPasswordOutcomeKind = {
  RESET: "reset",
  RESET_WITHOUT_ACCESS: "reset-without-access",
  SECOND_FACTOR_REQUIRED: "second-factor-required",
  SECOND_FACTOR_REFUSED: "second-factor-refused",
  RATE_LIMITED: "rate-limited",
  INVALID_LINK: "invalid-link",
  SUSPENDED: "suspended",
  DEACTIVATED: "deactivated",
  VALIDATION_ERROR: "validation-error",
} as const;
export type ResetPasswordOutcomeKind =
  (typeof ResetPasswordOutcomeKind)[keyof typeof ResetPasswordOutcomeKind];

/**
 * The typed result of resetting a password, mapped from the HTTP response by the
 * adapter so the UI never inspects a status code.
 *
 *  - `reset` — 204; the httpOnly session cookie is set server-side (the user is
 *    now signed in on this device).
 *  - `reset-without-access` — the password changed and the link is spent, and no
 *    session was opened: the person's organization suspended their access.
 *  - `invalid-link` — the token is dead; the screen shows the neutral access
 *    wall. Deliberately indistinguishable across every dead-token reason.
 *  - `suspended` / `deactivated` — 403; the account cannot be recovered this way
 *    and the screen shows the matching access wall.
 *  - `validation-error` — the password failed the server policy (422); the
 *    per-field violations surface on the form.
 *  - `second-factor-required` — the link and the password were accepted and the
 *    identity holds an enabled second factor; nothing was spent, and the same
 *    request repeated with a `code` completes the reset.
 *  - `second-factor-refused` — a code was sent and the API answered its uniform
 *    401 `unauthenticated`: the code was refused (or the identity changed in
 *    between). The link is not spent, so another code may be tried.
 *  - `rate-limited` — a budget refused the attempt before it was weighed; waiting
 *    is the remedy.
 *
 * Any other HTTP error (origin/CSRF rejection, transport fault) is NOT a reset
 * outcome and propagates so the form shows a generic, retryable error.
 */
export type ResetPasswordOutcome =
  | { kind: typeof ResetPasswordOutcomeKind.RESET }
  | { kind: typeof ResetPasswordOutcomeKind.RESET_WITHOUT_ACCESS }
  | { kind: typeof ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED }
  | { kind: typeof ResetPasswordOutcomeKind.SECOND_FACTOR_REFUSED }
  | { kind: typeof ResetPasswordOutcomeKind.RATE_LIMITED }
  | { kind: typeof ResetPasswordOutcomeKind.INVALID_LINK }
  | { kind: typeof ResetPasswordOutcomeKind.SUSPENDED }
  | { kind: typeof ResetPasswordOutcomeKind.DEACTIVATED }
  | {
      kind: typeof ResetPasswordOutcomeKind.VALIDATION_ERROR;
      violations: ProblemViolation[];
    };
