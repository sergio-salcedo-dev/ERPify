import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { ResourceListCopy } from "@/context/shared/resource/application/ResourceListCopy";

/** What the bank accounts list says about its own actions. */
export function useBankAccountsListCopy(): ResourceListCopy {
  const t = useTranslations("bankAccounts");
  const tComponents = useTranslations("components");
  return useMemo(
    () => ({
      deleted: () => t("list.deleted"),
      deletedMany: (count) => t("list.deletedMany", { count }),
      bulkBlocked: () => t("list.bulkBlocked"),
      bulkPartial: () => t("list.bulkPartial"),
      bulkPartialDetail: (failed, total) => t("list.bulkPartialDetail", { failed, total }),
      bulkUnknown: () => tComponents("delete.unknownMany"),
      selected: (count) => t("list.selected", { count }),
      selectionCleared: () => t("list.selectionCleared"),
      refreshed: () => t("list.refreshed"),
    }),
    [t, tComponents],
  );
}
