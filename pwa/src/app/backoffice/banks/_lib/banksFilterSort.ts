import type { DataTableSort } from "@/components/erpify";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import type { DateTimeProvider } from "@/context/shared/date-time-provider/domain/DateTimeProvider";

export interface BanksFilter {
  name: string;
  shortName: string;
  /** ISO `yyyy-mm-dd` (native date-picker format). Empty string means "no lower bound". */
  createdFrom: string;
  /** ISO `yyyy-mm-dd` (native date-picker format). Empty string means "no upper bound". */
  createdTo: string;
}

export type BanksSort = DataTableSort | null;

/** Default sort: alphabetical by name, A → Z. */
export const DEFAULT_SORT: BanksSort = { columnId: "name", direction: SortDirection.ASC };

export type BanksSortableColumn = "shortName" | "name" | "createdAt" | "updatedAt";

/** The columns the user can sort by, in the order the filters panel offers them. */
export const BANKS_SORTABLE_COLUMNS: readonly BanksSortableColumn[] = [
  "shortName",
  "name",
  "createdAt",
  "updatedAt",
];

export function isDefaultSort(sort: BanksSort): boolean {
  if (!sort || !DEFAULT_SORT) return sort === DEFAULT_SORT;
  return sort.columnId === DEFAULT_SORT.columnId && sort.direction === DEFAULT_SORT.direction;
}

export const EMPTY_FILTER: BanksFilter = {
  name: "",
  shortName: "",
  createdFrom: "",
  createdTo: "",
};

/**
 * Number of populated fields among the panel-hosted filters (short name +
 * created range). The name search lives in the always-visible toolbar, so the
 * "Filters (n)" badge and the auto-open heuristic only count what a collapsed
 * panel would otherwise hide. Whitespace-only values count as inactive.
 */
export function countPanelFilters(filter: BanksFilter): number {
  let count = 0;
  if (filter.shortName.trim()) count += 1;
  if (filter.createdFrom.trim()) count += 1;
  if (filter.createdTo.trim()) count += 1;
  return count;
}

export function hasActivePanelFilter(filter: BanksFilter): boolean {
  return countPanelFilters(filter) > 0;
}

/**
 * True when ANY filter is populated — the toolbar name search included.
 * Drives the Reset button: Reset clears `name` too (state is shared, only
 * its placement moved to the toolbar), so it must be reachable when the
 * search is the only active filter. The badge keeps using the panel-only
 * count above.
 */
export function hasActiveFilter(filter: BanksFilter): boolean {
  return Boolean(filter.name.trim()) || hasActivePanelFilter(filter);
}

/** What one active filter is, for a surface to put into words. */
export type FilterChipDescriptor =
  | { readonly key: "name" | "shortName"; readonly value: string }
  /** At least one bound is a real date; a pair is chronological whatever order it was typed in. */
  | { readonly key: "created"; readonly from: Date | null; readonly to: Date | null }
  /** `null` is the user's explicit "None". */
  | { readonly key: "sort"; readonly sort: BanksSort };

export type FilterChipKey = FilterChipDescriptor["key"];

function createdChip(filter: BanksFilter, dateTime: DateTimeProvider): FilterChipDescriptor | null {
  // A bound earns a place in the chip only when it resolves to a real date, so
  // a malformed value (reachable via external/URL state, never the min/max-
  // constrained pickers) is dropped instead of being echoed raw.
  const from = dateTime.parseISO(filter.createdFrom.trim());
  const to = dateTime.parseISO(filter.createdTo.trim());
  if (!from && !to) return null;
  // Present the span chronologically so an inverted pair never reads
  // "later – earlier".
  return from && to && dateTime.isAfter(from, to)
    ? { key: "created", from: to, to: from }
    : { key: "created", from, to };
}

/**
 * Descriptors for the always-visible active-filter chip bar. Mirrors the same
 * "active" rules as the badge/Reset helpers above; the name search lives in the
 * toolbar but still earns a chip so the bar is a complete summary. The sort
 * chip appears for any drift from {@link DEFAULT_SORT}, including the user's
 * explicit "None" (`null`).
 */
export function buildActiveFilterChips(
  filter: BanksFilter,
  sort: BanksSort,
  dateTime: DateTimeProvider,
): FilterChipDescriptor[] {
  const chips: FilterChipDescriptor[] = [];
  if (filter.name.trim()) chips.push({ key: "name", value: filter.name.trim() });
  if (filter.shortName.trim()) chips.push({ key: "shortName", value: filter.shortName.trim() });

  const created = createdChip(filter, dateTime);
  if (created) chips.push(created);

  if (!isDefaultSort(sort)) chips.push({ key: "sort", sort });
  return chips;
}
