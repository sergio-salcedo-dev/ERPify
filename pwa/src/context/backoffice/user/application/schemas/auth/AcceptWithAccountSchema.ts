import { z } from "zod";
import { existingPasswordSchema } from "./passwordPolicy";

/** The password a person already has: never checked against today's policy, which it may be older than. */
export const AcceptWithAccountSchema = z.object({
  currentPassword: existingPasswordSchema,
});
export type AcceptWithAccountFormValues = z.infer<typeof AcceptWithAccountSchema>;
