import { useTranslations } from "next-intl";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import type { FilterChipDescriptor } from "./banksFilterSort";
import type { BankColumnKey } from "./bankColumns";
import { useBankColumnLabels } from "./useBankColumnLabels";

const SORT_ARROW: Record<SortDirection, string> = {
  [SortDirection.ASC]: "↑",
  [SortDirection.DESC]: "↓",
};

/** Puts one active filter into words, in the language and date format of the surface. */
export function useBankFilterChipLabel(): (chip: FilterChipDescriptor) => string {
  const t = useTranslations("banks");
  const dates = useDateTimeProvider();
  const columns = useBankColumnLabels();

  const createdLabel = (from: Date | null, to: Date | null): string => {
    if (from && to) {
      return t("chips.createdBetween", {
        from: dates.formatToDate(from),
        to: dates.formatToDate(to),
      });
    }
    if (from) return t("chips.createdAfter", { date: dates.formatToDate(from) });
    return to ? t("chips.createdBefore", { date: dates.formatToDate(to) }) : "";
  };

  return (chip) => {
    switch (chip.key) {
      case "name":
        return t("chips.name", { value: chip.value });
      case "shortName":
        return t("chips.code", { value: chip.value });
      case "created":
        return createdLabel(chip.from, chip.to);
      case "sort":
        return chip.sort === null
          ? t("chips.unsorted")
          : t("chips.sorted", {
              column: columns[chip.sort.columnId as BankColumnKey] ?? chip.sort.columnId,
              arrow: SORT_ARROW[chip.sort.direction],
            });
    }
  };
}
