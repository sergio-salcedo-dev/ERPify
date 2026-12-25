import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { ResourceListCopy } from "@/context/shared/resource/application/ResourceListCopy";

/** What the users list says about its own actions. */
export function useUsersListCopy(): ResourceListCopy {
  const t = useTranslations("users");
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
