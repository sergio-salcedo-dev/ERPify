import { describe, expect, it } from "vitest";
import type { ZodType } from "zod";
import { ChangeUserRolesSchema } from "@/context/backoffice/user/application/schemas/ChangeUserRolesSchema";
import { InviteUserSchema } from "@/context/backoffice/user/application/schemas/InviteUserSchema";
import { AcceptInvitationSchema } from "@/context/backoffice/user/application/schemas/auth/AcceptInvitationSchema";
import { ChangePasswordSchema } from "@/context/backoffice/user/application/schemas/auth/ChangePasswordSchema";
import { ConfirmCurrentPasswordSchema } from "@/context/backoffice/user/application/schemas/auth/ConfirmCurrentPasswordSchema";
import { ForgotPasswordSchema } from "@/context/backoffice/user/application/schemas/auth/ForgotPasswordSchema";
import { MintRecoverySecretSchema } from "@/context/backoffice/user/application/schemas/auth/MintRecoverySecretSchema";
import { RedeemRecoverySecretSchema } from "@/context/backoffice/user/application/schemas/auth/RedeemRecoverySecretSchema";
import { ResetPasswordSchema } from "@/context/backoffice/user/application/schemas/auth/ResetPasswordSchema";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { serverFieldError } from "@/components/erpify";
import { receivedIn } from "@/context/shared/error/domain/problemLanguage";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderHookWithIntl } from "../../../_intl";

const SCHEMAS: Record<string, ZodType> = {
  ChangeUserRolesSchema,
  InviteUserSchema,
  AcceptInvitationSchema,
  ChangePasswordSchema,
  ConfirmCurrentPasswordSchema,
  ForgotPasswordSchema,
  MintRecoverySecretSchema,
  RedeemRecoverySecretSchema,
  ResetPasswordSchema,
};

/** One value per rule a field of these forms can break: nothing, blanks, too short, malformed, too long. */
const REFUSED = ["", "        ", "x", "not-an-email", "x".repeat(5000)];
const FIELDS = [
  "email",
  "password",
  "newPassword",
  "currentPassword",
  "confirmPassword",
  "code",
  "secret",
];

function messagesOf(schema: ZodType): string[] {
  const found = new Set<string>();
  for (const value of REFUSED) {
    const input = Object.fromEntries(FIELDS.map((field) => [field, value]));
    const result = schema.safeParse({ ...input, roles: [] });
    for (const issue of result.error?.issues ?? []) found.add(issue.message);
  }
  return [...found];
}

const fieldErrorIn = (locale: Locale) =>
  renderHookWithIntl(() => useFieldError(), locale).result.current;

describe("useFieldError", () => {
  it.each(Object.entries(SCHEMAS))("has catalogue words for every rule of %s", (_name, schema) => {
    const messages = messagesOf(schema);
    expect(messages.length).toBeGreaterThan(0);

    const english = fieldErrorIn(Locale.EN);
    const spanish = fieldErrorIn(Locale.ES);
    for (const message of messages) {
      // The English catalogue says exactly what the schema states, so the two cannot drift apart.
      expect(english({ message })).toEqual({ message });
      expect(spanish({ message })?.types).toBeUndefined();
      expect(spanish({ message })?.message).not.toBe(message);
    }
  });

  it("shows a message of the API as it came, declared English", () => {
    expect(fieldErrorIn(Locale.ES)({ message: "This address is reserved." })).toEqual({
      message: "This address is reserved.",
      types: { lang: Locale.EN },
    });
  });

  it("leaves an answer of the API as it came, in the language the answer stated", () => {
    const refusal = serverFieldError(
      receivedIn(
        {
          type: "x",
          title: "La contraseña no es correcta.",
          status: 422,
          instance: "i",
          "correlation-id": "c",
        },
        Locale.ES,
      ),
    );
    expect(fieldErrorIn(Locale.EN)(refusal)).toBe(refusal);
  });

  it("answers nothing for a field with no error", () => {
    expect(fieldErrorIn(Locale.ES)(undefined)).toBeUndefined();
  });
});
