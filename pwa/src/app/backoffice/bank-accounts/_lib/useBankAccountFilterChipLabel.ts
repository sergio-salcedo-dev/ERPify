import { useTranslations } from "next-intl";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import type { BankAccountsSortableColumn, FilterChipDescriptor } from "./bankAccountsFilterSort";
import { useBankAccountSortLabels } from "./useBankAccountSortLabels";

const SORT_ARROW: Record<SortDirection, string> = {
  [SortDirection.ASC]: "↑",
  [SortDirection.DESC]: "↓",
};

/** Puts one active filter into words, in the language of the surface. */
export function useBankAccountFilterChipLabel(): (chip: FilterChipDescriptor) => string {
  const t = useTranslations("bankAccounts");
  const columns = useBankAccountSortLabels();

  return (chip) => {
    switch (chip.key) {
      case "holderName":
        return t("chips.holder", { value: chip.value });
      case "alias":
        return t("chips.alias", { value: chip.value });
      case "bank":
        return t("chips.bank", { value: chip.value });
      case "sort":
        return chip.sort === null
          ? t("chips.unsorted")
          : t("chips.sorted", {
              column:
                columns[chip.sort.columnId as BankAccountsSortableColumn] ?? chip.sort.columnId,
              arrow: SORT_ARROW[chip.sort.direction],
            });
    }
  };
}
