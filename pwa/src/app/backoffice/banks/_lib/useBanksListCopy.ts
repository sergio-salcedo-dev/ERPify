import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { ResourceListCopy } from "@/context/shared/resource/application/ResourceListCopy";

/** What the banks list says about its own actions. */
export function useBanksListCopy(): ResourceListCopy {
  const t = useTranslations("banks");
  return useMemo(
    () => ({
      deleted: () => t("list.deleted"),
      deletedMany: (count) => t("list.deletedMany", { count }),
      bulkBlocked: () => t("list.bulkBlocked"),
      bulkPartial: () => t("list.bulkPartial"),
      bulkPartialDetail: (failed, total) => t("list.bulkPartialDetail", { failed, total }),
      selected: (count) => t("list.selected", { count }),
      selectionCleared: () => t("list.selectionCleared"),
      refreshed: () => t("list.refreshed"),
    }),
    [t],
  );
}
