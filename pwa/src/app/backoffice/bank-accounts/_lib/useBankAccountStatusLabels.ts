import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { BankAccountStatus } from "@/context/backoffice/bankaccount/domain/BankAccount";

/** What each lifecycle status is called; the API sends the wire identity, never a label. */
export function useBankAccountStatusLabels(): Readonly<Record<BankAccountStatus, string>> {
  const t = useTranslations("bankAccounts");
  return useMemo(
    () => ({
      ACTIVE: t("status.active"),
      INACTIVE: t("status.inactive"),
      CLOSED: t("status.closed"),
    }),
    [t],
  );
}
