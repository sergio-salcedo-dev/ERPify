/**
 * What a write that re-proves the caller's password presents: the current password and, when the caller holds an
 * enabled second factor, a code of that factor — the six digits an authenticator shows, or one of the recovery codes
 * issued with it. The API verifies the password first and the code after it, so a wrong password is still answered
 * `invalid-current-password` and a missing or refused code `invalid-second-factor-code`.
 *
 * Both are credentials: they travel in a request body and live in the form that collected them, never in storage, a
 * URL or a log. Their wire shape is the adapters' business (`passwordProofBody`).
 */
export interface PasswordProof {
  readonly currentPassword: string;
  readonly code?: string;
}
