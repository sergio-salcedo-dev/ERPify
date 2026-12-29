import type { Identity } from "./Identity";
import type { PasswordProof } from "./PasswordProof";

/**
 * The credential change a signed-in identity performs on itself: the proof of the current credential (the password
 * and, when the identity holds an enabled second factor, its code) and the new password.
 */
export interface ChangePasswordCommand extends PasswordProof {
  newPassword: string;
}

/** What a replaced password left the device with. */
export const PasswordChange = {
  SIGNED_IN: "signed-in",
  /** The person was suspended while the change was in flight: it stands, and no session was opened. */
  ACCESS_SUSPENDED: "access-suspended",
} as const;
export type PasswordChange = (typeof PasswordChange)[keyof typeof PasswordChange];

/**
 * Port for the signed-in identity: resolving it from the gated `who-am-i`
 * endpoint and changing its own credential. The adapter owns the HTTP calls and
 * the 401 mapping, so the access layer depends on this domain contract (DIP) and
 * never touches `fetch` / status codes.
 */
export interface IdentityRepository {
  /**
   * The signed-in identity, or `null` when there is no live session (401).
   *
   * Rejects with `IdentityUnavailableError` when the server, or a gateway in front of it, says it
   * cannot decide (502/503/504): that is an outage, not a missing session, and the caller must not
   * treat it as one. Any other failure rejects with whatever the transport raised.
   */
  me(): Promise<Identity | null>;

  /**
   * Replace the signed-in identity's password, proving ownership with the
   * current one. Resolves once it is replaced, saying whether
   * this device is still signed in; every rejection is the transport's
   * `HttpError`, so the caller reads the problem `type` (`invalid-current-password`,
   * `invalid-second-factor-code`, `new-password-must-differ`) rather than a bespoke outcome union.
   */
  changePassword(command: ChangePasswordCommand): Promise<PasswordChange>;
}
