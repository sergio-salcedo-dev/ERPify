import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { BankColumnKey } from "./bankColumns";

/** What each bank column is called: one source for the table, its picker and the sort control. */
export function useBankColumnLabels(): Readonly<Record<BankColumnKey, string>> {
  const t = useTranslations("banks");
  return useMemo(
    () => ({
      shortName: t("fields.code"),
      name: t("fields.name"),
      status: t("fields.status"),
      accounts: t("fields.accounts"),
      updatedAt: t("fields.updated"),
      createdAt: t("fields.created"),
    }),
    [t],
  );
}
