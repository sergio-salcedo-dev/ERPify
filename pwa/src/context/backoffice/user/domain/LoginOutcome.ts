/**
 * The `ProblemDetails.type` discriminators the login adapter routes on. Several
 * 403 responses share the status but mean different things — the type, never the
 * status alone, decides the outcome: `account-suspended` and `account-deactivated`
 * each map to their access wall, while a generic `forbidden` 403 (an origin or CSRF
 * rejection) is not a login outcome and is rethrown. The API refuses a suspended,
 * deactivated or locked identity with the uniform 401 before checking its password;
 * the two walls remain for a suspension that lands while a sign-in is in flight.
 *
 * `second-factor-required` is a 401 like a wrong password, and only its type tells the two apart: the password was
 * right and the identity holds an enabled second factor, so the form asks for a code and repeats the request.
 */
export const LoginProblemType = {
  SECOND_FACTOR_REQUIRED: "second-factor-required",
  RATE_LIMITED: "rate-limited",
  ACCOUNT_SUSPENDED: "account-suspended",
  ACCOUNT_DEACTIVATED: "account-deactivated",
  FORBIDDEN: "forbidden",
} as const;
export type LoginProblemType = (typeof LoginProblemType)[keyof typeof LoginProblemType];

/**
 * The kinds of a {@link LoginOutcome}. Named constants keep the discriminant
 * grep-able and out of magic strings at both the adapter and the form.
 */
export const LoginOutcomeKind = {
  AUTHENTICATED: "authenticated",
  SECOND_FACTOR_REQUIRED: "second-factor-required",
  RATE_LIMITED: "rate-limited",
  INVALID_CREDENTIALS: "invalid-credentials",
  SUSPENDED: "suspended",
  DEACTIVATED: "deactivated",
  REQUEST_FAILED: "request-failed",
} as const;
export type LoginOutcomeKind = (typeof LoginOutcomeKind)[keyof typeof LoginOutcomeKind];

/**
 * The typed result of a sign-in attempt, mapped from the HTTP response by the
 * adapter so the UI never inspects a status code. Neutrality is preserved:
 * `invalid-credentials` collapses wrong-password, unknown-email, invited, and a
 * suspended, deactivated or locked identity into one indistinguishable outcome.
 * `request-failed` is a transient server error
 * (e.g. a 503 while finalising the session) the user can retry — kept distinct
 * from `invalid-credentials` so a correct sign-in is never mislabelled as a
 * credentials problem.
 *
 * `second-factor-required` is visible only to a holder of the right password: nothing was spent and no session
 * exists, and the same request repeated with a `code` completes the sign-in. A refused code is answered exactly as a
 * wrong password, so it comes back as `invalid-credentials` — the form, which knows it sent a code, words it.
 * `rate-limited` is the second step's per-identity code budget refusing a request that carried a code, before the
 * code was weighed: waiting is the remedy. A 429 to the password alone stays `invalid-credentials`.
 */
export type LoginOutcome =
  | { kind: typeof LoginOutcomeKind.AUTHENTICATED }
  | { kind: typeof LoginOutcomeKind.SECOND_FACTOR_REQUIRED }
  | { kind: typeof LoginOutcomeKind.RATE_LIMITED }
  | { kind: typeof LoginOutcomeKind.INVALID_CREDENTIALS }
  | { kind: typeof LoginOutcomeKind.SUSPENDED }
  | { kind: typeof LoginOutcomeKind.DEACTIVATED }
  | { kind: typeof LoginOutcomeKind.REQUEST_FAILED };
