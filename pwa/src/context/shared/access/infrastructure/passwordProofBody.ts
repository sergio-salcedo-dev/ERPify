import type { PasswordProof } from "../domain/PasswordProof";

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
