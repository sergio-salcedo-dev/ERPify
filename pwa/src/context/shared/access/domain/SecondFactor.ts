/**
 * The `ProblemDetails.type` values the API mints for the second factor (`docs/api-error-contract.md`, "Two-step
 * verification enrolment", "Second step", "Administrative second-factor reset"). The client routes on these, never on
 * a status alone: `second-factor-required` and a refused code are both 401s on the sign-in routes, and the enrolment's
 * 403 and 409s each mean something else.
 */
export const SecondFactorProblemType = {
  /** A correct credential without a code, on sign-in, reset completion or recovery redemption: ask, then repeat. */
  REQUIRED: "second-factor-required",
  /** A re-proof whose password verified but whose code is missing or refused; also a refused confirmation. */
  INVALID_CODE: "invalid-second-factor-code",
  /** An enabled factor is never re-issued: disabling it first is the remedy. */
  ALREADY_ENABLED: "second-factor-already-enabled",
  /** No enrolment to confirm (or it closed: ten minutes or five wrong codes), or no enabled factor to act on. */
  NOT_ENROLLED: "second-factor-not-enrolled",
  /** The reset of a hard-locked factor needs the administrator's explicit confirmation. */
  LOCKED_CONFIRMATION_REQUIRED: "second-factor-locked-confirmation-required",
  /** An administrator's own factor is turned off from the profile, never through the reset. */
  SELF_RESET_FORBIDDEN: "self-second-factor-reset-forbidden",
} as const;
export type SecondFactorProblemType =
  (typeof SecondFactorProblemType)[keyof typeof SecondFactorProblemType];

/**
 * The one response that ever carries an authenticator's secret: base32 for typing it in by hand, and the
 * `otpauth://` URI an authenticator app imports. Shown while the enrolment is confirmed and discarded after.
 */
export interface TotpEnrolment {
  readonly secret: string;
  readonly provisioningUri: string;
}

/** A confirmed enrolment: when the factor took effect, and the recovery codes shown this once and never again. */
export interface EnabledSecondFactor {
  readonly enabledAt: string;
  readonly recoveryCodes: readonly string[];
  /** The person's organization suspended them meanwhile: the factor is on and this device was not signed back in. */
  readonly accessSuspended: boolean;
}

/**
 * The confirmation answered 2xx and its body could not be read: the factor is very likely on, every other session has
 * been ended, and the recovery codes it issued were shown to nobody. The remedy is to issue new ones.
 */
export class SecondFactorActivationUnreadable extends Error {
  constructor(options?: { cause?: unknown }) {
    super(
      "The second factor's activation answered, but its recovery codes could not be read.",
      options,
    );
    this.name = "SecondFactorActivationUnreadable";
  }
}
