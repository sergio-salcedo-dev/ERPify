import { z } from "zod";
import {
  EMAIL_INVALID_MESSAGE,
  EMAIL_REQUIRED_MESSAGE,
  EMAIL_TOO_LONG_MESSAGE,
  USER_EMAIL_MAX_LENGTH,
} from "../UserCreateSchema";

/**
 * Requesting a reset link takes only the email. The limit lives in `.max()` so
 * an over-length paste surfaces the "must not exceed" error rather than being
 * silently truncated. Messages mirror the login schema so one set of UI
 * assertions covers both surfaces.
 */
export const ForgotPasswordSchema = z.object({
  email: z
    .string({ error: EMAIL_REQUIRED_MESSAGE })
    .trim()
    .min(1, EMAIL_REQUIRED_MESSAGE)
    .max(USER_EMAIL_MAX_LENGTH, EMAIL_TOO_LONG_MESSAGE)
    .email(EMAIL_INVALID_MESSAGE),
});
export type ForgotPasswordFormValues = z.infer<typeof ForgotPasswordSchema>;
