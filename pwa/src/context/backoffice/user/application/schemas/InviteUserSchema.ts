import { z } from "zod";
import { Role } from "@/context/shared/access/domain/Role";
import {
  EMAIL_INVALID_MESSAGE,
  EMAIL_TOO_LONG_MESSAGE,
  ROLES_REQUIRED_MESSAGE,
  USER_EMAIL_MAX_LENGTH,
} from "./UserCreateSchema";
import { existingPasswordSchema } from "./auth/passwordPolicy";
import { optionalSecondFactorCodeSchema } from "./auth/secondFactorCode";

export const EMAIL_WANTED_MESSAGE = "An email is required.";

/**
 * Invitation alta form: an email plus at least one role. No password for the invitee (they set it on accept)
 * and no status (INVITED by construction). Field messages mirror the API's 422 strings — the request DTO's
 * `#[Assert\NotBlank]` / `#[Assert\Email]` / `#[Assert\Count]` — so one set of assertions covers both ends and a
 * server violation maps cleanly onto the matching field.
 *
 * `currentPassword` is the INVITER's own password, and it is required if and only if ADMIN is among the roles:
 * granting administrator is authority a session alone does not prove, while every other role is not. It reuses
 * `existingPasswordSchema` (presence and the API's ceiling, never the new-password policy), because the only
 * thing that can be wrong with a working password is that it does not match. `code` is the inviter's own
 * second-factor code, asked for beside that password when the inviter holds an enabled factor.
 */
export const InviteUserSchema = z
  .object({
    email: z
      .string({ error: EMAIL_WANTED_MESSAGE })
      .trim()
      .min(1, EMAIL_WANTED_MESSAGE)
      .max(USER_EMAIL_MAX_LENGTH, EMAIL_TOO_LONG_MESSAGE)
      .email(EMAIL_INVALID_MESSAGE),
    roles: z.array(z.enum(Role)).min(1, ROLES_REQUIRED_MESSAGE),
    currentPassword: z.string().optional(),
    code: optionalSecondFactorCodeSchema.optional(),
  })
  .superRefine((value, ctx) => {
    if (!value.roles.includes(Role.ADMIN)) return;
    const proof = existingPasswordSchema.safeParse(value.currentPassword ?? "");
    if (proof.success) return;
    for (const issue of proof.error.issues) {
      ctx.addIssue({ code: "custom", path: ["currentPassword"], message: issue.message });
    }
  });
export type InviteUserFormValues = z.infer<typeof InviteUserSchema>;
