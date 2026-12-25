import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { BankAccountsSortableColumn } from "./bankAccountsFilterSort";

/** What each sortable field is called, in the sort control and in the chip that reports the sort. */
export function useBankAccountSortLabels(): Readonly<Record<BankAccountsSortableColumn, string>> {
  const t = useTranslations("bankAccounts");
  return useMemo(
    () => ({
      holderName: t("fields.holder"),
      createdAt: t("fields.created"),
      updatedAt: t("fields.updated"),
    }),
    [t],
  );
}
