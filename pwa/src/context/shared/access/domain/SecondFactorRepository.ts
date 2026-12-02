import type { PasswordProof } from "./PasswordProof";
import type { EnabledSecondFactor, TotpEnrolment } from "./SecondFactor";

/** The container key the {@link SecondFactorRepository} port is bound under. */
export const SECOND_FACTOR_REPOSITORY_KEY = "SecondFactorRepository";

/**
 * Port for the signed-in identity's own second factor: enrolling an authenticator, confirming it, re-issuing the
 * recovery codes and turning it off. A sibling of the recovery-secret port rather than a member of it: a standby
 * credential and a second step are separate capabilities.
 *
 * The adapter owns the HTTP calls and the envelopes; every rejection is the transport's `HttpError`, so callers read
 * the problem `type` ({@link SecondFactorProblemType}) and never a status code.
 */
export interface SecondFactorRepository {
  /**
   * Starts (or restarts) an enrolment behind the password and returns the secret — the only time it is returned. The
   * factor gates nothing until {@link confirm} accepts a code computed from it.
   */
  enrol(proof: PasswordProof): Promise<TotpEnrolment>;

  /**
   * Enables the pending factor with a code from the authenticator and returns the recovery codes, shown once. Every
   * other session of the identity is ended and this device is signed back in.
   */
  confirm(code: string): Promise<EnabledSecondFactor>;

  /** Issues a fresh set of recovery codes behind the password and a code; every earlier code stops working. */
  regenerateRecoveryCodes(proof: PasswordProof): Promise<readonly string[]>;

  /** Turns the factor off behind the password and a code (an app code or a recovery code). */
  disable(proof: PasswordProof): Promise<void>;
}
