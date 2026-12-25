import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { BankAccountColumnKey } from "./bankAccountColumns";

/** What each account column is called: one source for the tables and the column picker. */
export function useBankAccountColumnLabels(): Readonly<Record<BankAccountColumnKey, string>> {
  const t = useTranslations("bankAccounts");
  return useMemo(
    () => ({
      bank: t("fields.bank"),
      holderName: t("fields.holder"),
      iban: t("fields.iban"),
      alias: t("fields.alias"),
      bic: t("fields.bic"),
      currency: t("fields.currency"),
      status: t("fields.status"),
    }),
    [t],
  );
}
