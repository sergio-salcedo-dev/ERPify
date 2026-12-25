import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { PasswordProof } from "../domain/PasswordProof";

/**
 * The wire members of a {@link PasswordProof}: the whole body of a route that takes nothing else. Every other
 * re-proving route declares the same two beside its own, and assigns this to its own body type.
 */
export type PasswordProofBody = ApiRequestBody<"iam_me_mint_recovery_secret">;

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
