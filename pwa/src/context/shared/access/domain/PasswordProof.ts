/**
 * What a write that re-proves the caller's password presents: the current password and, when the caller holds an
 * enabled second factor, a code of that factor — the six digits an authenticator shows, or one of the recovery codes
 * issued with it. The API verifies the password first and the code after it, so a wrong password is still answered
 * `invalid-current-password` and a missing or refused code `invalid-second-factor-code`.
 *
 * Both are credentials: they travel in a request body and live in the form that collected them, never in storage, a
 * URL or a log.
 */
export interface PasswordProof {
  readonly currentPassword: string;
  readonly code?: string;
}

/** The wire members of a {@link PasswordProof}, as every re-proving route declares them. */
export interface PasswordProofBody {
  currentPassword: string;
  code?: string;
}

/**
 * The body members for `proof`. A blank code is left out rather than sent: the routes evaluate a code that is present,
 * so an empty one would spend a refusal on a field the user never filled.
 */
export function passwordProofBody(proof: PasswordProof): PasswordProofBody {
  const code = proof.code?.trim();
  return code
    ? { currentPassword: proof.currentPassword, code }
    : { currentPassword: proof.currentPassword };
}
