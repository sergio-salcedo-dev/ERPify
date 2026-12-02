import { z } from "zod";
import { existingPasswordSchema } from "./passwordPolicy";
import { optionalSecondFactorCodeSchema } from "./secondFactorCode";

/**
 * Minting the account's recovery secret proves ownership with the credential that already
 * exists, so it reuses `existingPasswordSchema` — presence and the API's ceiling, never the
 * new-password policy. Applying the policy's floor here would tell the user their working
 * password is "too short" when the only thing that can be wrong is that it does not match.
 *
 * `code` is the caller's second-factor code, asked for only when the caller holds an enabled factor
 * (`useSecondFactorProof`); the schema bounds it and leaves its presence to that decision.
 */
export const MintRecoverySecretSchema = z.object({
  currentPassword: existingPasswordSchema,
  code: optionalSecondFactorCodeSchema.optional(),
});
export type MintRecoverySecretFormValues = z.infer<typeof MintRecoverySecretSchema>;
