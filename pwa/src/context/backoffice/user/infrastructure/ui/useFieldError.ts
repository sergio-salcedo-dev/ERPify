"use client";

import { languageOfFieldError, type FieldErrorText } from "@/components/erpify";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
import { EMAIL_WANTED_MESSAGE } from "../../application/schemas/InviteUserSchema";
import {
  EMAIL_INVALID_MESSAGE,
  EMAIL_REQUIRED_MESSAGE,
  EMAIL_TOO_LONG_MESSAGE,
  ROLES_REQUIRED_MESSAGE,
  USER_EMAIL_MAX_LENGTH,
} from "../../application/schemas/UserCreateSchema";
import {
  CURRENT_PASSWORD_REQUIRED_MESSAGE,
  EXISTING_PASSWORD_MAX_LENGTH,
  EXISTING_PASSWORD_TOO_LONG_MESSAGE,
  PASSWORD_BLANK_MESSAGE,
  PASSWORD_MAX_LENGTH,
  PASSWORD_MIN_LENGTH,
  PASSWORD_TOO_LONG_MESSAGE,
  PASSWORD_TOO_SHORT_MESSAGE,
} from "../../application/schemas/auth/passwordPolicy";
import {
  RECOVERY_SECRET_MAX_LENGTH,
  RECOVERY_SECRET_REQUIRED_MESSAGE,
  RECOVERY_SECRET_TOO_LONG_MESSAGE,
} from "../../application/schemas/auth/RedeemRecoverySecretSchema";
import {
  SECOND_FACTOR_CODE_MAX_LENGTH,
  SECOND_FACTOR_CODE_RENEW_MESSAGE,
  SECOND_FACTOR_CODE_REQUIRED_MESSAGE,
  SECOND_FACTOR_CODE_TOO_LONG_MESSAGE,
} from "../../application/schemas/auth/secondFactorCode";

/**
 * Turns the error a form holds into the one its field shows. The schemas word their issues in English, as a stable
 * name for each rule; the words a person reads are the catalogue's. An error that states its language is the API's
 * ({@link serverFieldError}) and is shown as it came, and so is a message no schema states, declared English.
 */
export function useFieldError(): (error: FieldErrorText | undefined) => FieldErrorText | undefined {
  const t = useSurfaceTranslations("validation");

  const wordsOf = (message: string): string | undefined => {
    switch (message) {
      case EMAIL_REQUIRED_MESSAGE:
        return t("email.missing");
      case EMAIL_WANTED_MESSAGE:
        return t("email.wanted");
      case EMAIL_TOO_LONG_MESSAGE:
        return t("email.tooLong", { max: USER_EMAIL_MAX_LENGTH });
      case EMAIL_INVALID_MESSAGE:
        return t("email.invalid");
      case ROLES_REQUIRED_MESSAGE:
        return t("roles.missing");
      case CURRENT_PASSWORD_REQUIRED_MESSAGE:
        return t("password.missing");
      case PASSWORD_TOO_SHORT_MESSAGE:
        return t("password.tooShort", { min: PASSWORD_MIN_LENGTH });
      case PASSWORD_TOO_LONG_MESSAGE:
        return t("password.tooLong", { max: PASSWORD_MAX_LENGTH });
      case EXISTING_PASSWORD_TOO_LONG_MESSAGE:
        return t("password.tooLong", { max: EXISTING_PASSWORD_MAX_LENGTH });
      case PASSWORD_BLANK_MESSAGE:
        return t("password.blank");
      case SECOND_FACTOR_CODE_REQUIRED_MESSAGE:
        return t("code.missing");
      case SECOND_FACTOR_CODE_RENEW_MESSAGE:
        return t("code.renew");
      case SECOND_FACTOR_CODE_TOO_LONG_MESSAGE:
        return t("code.tooLong", { max: SECOND_FACTOR_CODE_MAX_LENGTH });
      case RECOVERY_SECRET_REQUIRED_MESSAGE:
        return t("secret.missing");
      case RECOVERY_SECRET_TOO_LONG_MESSAGE:
        return t("secret.tooLong", { max: RECOVERY_SECRET_MAX_LENGTH });
      default:
        return undefined;
    }
  };

  return (error) => {
    if (error?.message === undefined || languageOfFieldError(error) !== undefined) return error;
    const words = wordsOf(error.message);
    return words === undefined
      ? { message: error.message, types: { lang: Locale.EN } }
      : { message: words };
  };
}
