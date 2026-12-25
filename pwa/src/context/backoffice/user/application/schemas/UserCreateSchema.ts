import { z } from "zod";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";

/** Mirror of the API's email length cap. */
export const USER_EMAIL_MAX_LENGTH = 255;

export const EMAIL_REQUIRED_MESSAGE = "The email field is required.";
export const EMAIL_TOO_LONG_MESSAGE = "The email must not exceed 255 characters.";
export const EMAIL_INVALID_MESSAGE = "Enter a valid email address.";
export const ROLES_REQUIRED_MESSAGE = "Select at least one role.";

export const UserCreateSchema = z.object({
  email: z
    .string({ error: EMAIL_REQUIRED_MESSAGE })
    .trim()
    .min(1, EMAIL_REQUIRED_MESSAGE)
    .max(USER_EMAIL_MAX_LENGTH, EMAIL_TOO_LONG_MESSAGE)
    .email(EMAIL_INVALID_MESSAGE),
  roles: z.array(z.enum(Role)).min(1, ROLES_REQUIRED_MESSAGE),
  status: z.enum(UserStatus),
});
export type UserCreateFormValues = z.infer<typeof UserCreateSchema>;
