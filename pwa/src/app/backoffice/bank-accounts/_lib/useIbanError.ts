import type { FieldError } from "react-hook-form";
import { useTranslations } from "next-intl";
import { IBAN_MAX_LENGTH } from "@/context/backoffice/bankaccount/application/schemas/BankAccountSchema";

/**
 * The sentence for the IBAN rule a value broke. The account form and the IBAN search check the same
 * field with the same schema, so they refuse it in the same words.
 */
export function useIbanError(): (error: FieldError | undefined) => string | undefined {
  const t = useTranslations("bankAccounts");
  return (error) => {
    switch (error?.type) {
      case undefined:
        return undefined;
      case "too_big":
        return t("form.ibanTooLong", { max: IBAN_MAX_LENGTH });
      case "invalid_format":
        return t("form.ibanInvalid");
      default:
        return t("form.ibanRequired");
    }
  };
}
