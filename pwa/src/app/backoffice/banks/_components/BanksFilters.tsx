"use client";

import { useEffect, useId, useRef, useState, type ChangeEvent, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import { useDebouncedValue } from "@/context/shared/search/infrastructure/useDebouncedValue";
import { useSlashFocus } from "@/context/shared/keyboard/infrastructure/useSlashFocus";
import { Search, SlidersHorizontal } from "lucide-react";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { DatePickerField, FormField } from "@/components/erpify";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import {
  BANKS_SORTABLE_COLUMNS,
  DEFAULT_SORT,
  buildActiveFilterChips,
  countPanelFilters,
  hasActiveFilter,
  hasActivePanelFilter,
  isDefaultSort,
  type BanksFilter,
  type BanksSort,
  type BanksSortableColumn,
  type FilterChipKey,
} from "../_lib/banksFilterSort";
import { useBankColumnLabels } from "../_lib/useBankColumnLabels";
import { BanksActiveFilters } from "./BanksActiveFilters";

interface BanksFiltersProps {
  filter: BanksFilter;
  onFilterChange: (next: BanksFilter) => void;
  sort: BanksSort;
  onSortChange: (next: BanksSort) => void;
  onReset: () => void;
  /**
   * Initial open state. When omitted the panel starts collapsed if no panel
   * filters are active and the sort is at its default — so a user landing on
   * the page with pre-set panel filters / sort (e.g. from future URL state)
   * sees them immediately. The name search is always visible and never forces
   * the panel open.
   */
  defaultOpen?: boolean;
  /**
   * Optional control rendered on the leading edge of the toolbar (left on
   * tablet/desktop, below the full-width Filters button on mobile). The banks
   * list passes its view/density toggles here; they share the toolbar row
   * with the always-visible name search and the Filters button from `sm` up.
   */
  leading?: ReactNode;
}

const NONE_SORT_VALUE = "__none__" as const;
const FILTER_DEBOUNCE_MS = 300;

export function BanksFilters({
  filter,
  onFilterChange,
  sort,
  onSortChange,
  onReset,
  defaultOpen,
  leading,
}: Readonly<BanksFiltersProps>) {
  const t = useTranslations("banks");
  const columnLabels = useBankColumnLabels();
  const dates = useDateTimeProvider();
  const panelId = useId();
  const [open, setOpen] = useState<boolean>(
    defaultOpen ?? (hasActivePanelFilter(filter) || !isDefaultSort(sort)),
  );
  const searchRef = useRef<HTMLInputElement>(null);
  const toggleRef = useRef<HTMLButtonElement>(null);
  const pendingToggleFocus = useRef(false);

  // Local mirror of the text filters so typing stays instant while the
  // (expensive) parent re-filter is debounced. Synced back down when the
  // parent changes the filter externally (e.g. the Reset button).
  //
  // We use the React getDerivedState-during-render idiom: store the previous
  // prop value as state, compare it to the new prop during render, and call
  // setState inline (not in an effect) so no double-render or lint error occurs.
  const [nameInput, setNameInput] = useState(filter.name);
  const [shortNameInput, setShortNameInput] = useState(filter.shortName);
  const [prevFilterName, setPrevFilterName] = useState(filter.name);
  const [prevFilterShortName, setPrevFilterShortName] = useState(filter.shortName);

  if (prevFilterName !== filter.name) {
    setPrevFilterName(filter.name);
    setNameInput(filter.name);
  }
  if (prevFilterShortName !== filter.shortName) {
    setPrevFilterShortName(filter.shortName);
    setShortNameInput(filter.shortName);
  }

  const debouncedName = useDebouncedValue(nameInput, FILTER_DEBOUNCE_MS);
  const debouncedShortName = useDebouncedValue(shortNameInput, FILTER_DEBOUNCE_MS);
  // A value whose delay has just elapsed can still be waiting to render when Reset or a chip clears the box.
  // Only what the box still shows is committed, or the cleared text would come back.
  const settled = debouncedName === nameInput && debouncedShortName === shortNameInput;

  useEffect(() => {
    if (!settled) return;
    if (debouncedName === filter.name && debouncedShortName === filter.shortName) {
      return;
    }
    onFilterChange({ ...filter, name: debouncedName, shortName: debouncedShortName });
    // We intentionally only react to the debounced values; `filter` is read
    // as the latest closure value each render.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedName, debouncedShortName, settled]);

  useSlashFocus(searchRef);

  const updateText =
    (field: "name" | "shortName") =>
    (event: ChangeEvent<HTMLInputElement>): void => {
      const next = event.target.value;
      if (field === "name") {
        setNameInput(next);
      } else {
        setShortNameInput(next);
      }
    };

  const handleReset = (): void => {
    // Clear local input state too: relying on the parent→child sync alone
    // misses the case where Reset fires before the debounce propagated the
    // typed value (parent filter.name is still ""), which would otherwise
    // leave the stale text in the box and let the pending debounce re-apply
    // it. Clearing the local state here also cancels that pending timer.
    setNameInput("");
    setShortNameInput("");
    onReset();
  };

  const chips = buildActiveFilterChips(filter, sort, dates);

  const willEmptyAfter = (nextFilter: BanksFilter, nextSort: BanksSort): boolean =>
    !hasActiveFilter(nextFilter) && isDefaultSort(nextSort);

  const handleClearAll = (): void => {
    pendingToggleFocus.current = true;
    handleReset();
  };

  const handleRemoveChip = (key: FilterChipKey): void => {
    let nextFilter = filter;
    let nextSort = sort;
    switch (key) {
      case "name":
        nextFilter = { ...filter, name: "" };
        setNameInput("");
        break;
      case "shortName":
        nextFilter = { ...filter, shortName: "" };
        setShortNameInput("");
        break;
      case "created":
        nextFilter = { ...filter, createdFrom: "", createdTo: "" };
        break;
      case "sort":
        nextSort = DEFAULT_SORT;
        break;
    }
    if (willEmptyAfter(nextFilter, nextSort)) {
      pendingToggleFocus.current = true;
    }
    if (nextSort !== sort) onSortChange(nextSort);
    if (nextFilter !== filter) onFilterChange(nextFilter);
  };

  const updateDate =
    (field: "createdFrom" | "createdTo") =>
    (next: string): void => {
      onFilterChange({ ...filter, [field]: next });
    };

  const handleSortColumnChange = (event: ChangeEvent<HTMLSelectElement>): void => {
    const value = event.target.value;
    if (value === NONE_SORT_VALUE) {
      onSortChange(null);
      return;
    }
    const direction = sort?.direction ?? SortDirection.ASC;
    onSortChange({ columnId: value as BanksSortableColumn, direction });
  };

  const handleSortDirectionChange = (event: ChangeEvent<HTMLSelectElement>): void => {
    if (!sort) return;
    onSortChange({ ...sort, direction: event.target.value as SortDirection });
  };

  const activeCount = countPanelFilters(filter);
  const hasActive = activeCount > 0;
  const sortDrift = !isDefaultSort(sort);
  // Reset clears the toolbar name search too, so its visibility must track
  // ALL filters — not just the panel-only count behind the badge.
  const canReset = hasActiveFilter(filter) || sortDrift;
  // Panel-scoped wording on purpose: the badge counts only panel-hosted filters
  // (the name search lives in the toolbar and is summarised by the chip bar), so
  // "in this panel" avoids reading as a grand total of every active filter.
  const toggleLabel = hasActive
    ? t("filters.toggleActive", { count: activeCount })
    : t("filters.toggle");

  useEffect(() => {
    if (!canReset && pendingToggleFocus.current) {
      pendingToggleFocus.current = false;
      toggleRef.current?.focus();
    }
  }, [canReset]);

  const sortColumnValue = sort?.columnId ?? NONE_SORT_VALUE;
  const sortDirectionValue = sort?.direction ?? SortDirection.ASC;
  const sortDirectionDisabled = !sort;

  const selectClassName =
    "border-border bg-background text-foreground focus-visible:ring-ring h-9 any-pointer-coarse:h-11 w-full rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none disabled:opacity-50";

  return (
    <section
      className="banks-filters"
      aria-label={t("filters.label")}
      data-testid="banks-filters"
      data-open={open ? "true" : "false"}
    >
      <div className="banks-filters__toolbar flex flex-col gap-3 sm:flex-row sm:items-stretch sm:justify-end">
        {leading ? (
          // Mobile: sits below the search + Filters stack, right-aligned to
          // mirror the previous standalone toggle row. Tablet+: leads the
          // right-aligned cluster (toggles, then search, then Filters).
          <div className="banks-filters__leading order-3 flex justify-end sm:order-1 sm:items-center sm:justify-start">
            {leading}
          </div>
        ) : null}
        <div className="banks-filters__search relative order-1 w-full sm:order-2 sm:w-64 sm:self-center">
          <Search
            className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2"
            aria-hidden="true"
          />
          <Input
            ref={searchRef}
            type="search"
            value={nameInput}
            onChange={updateText("name")}
            placeholder={t("filters.searchPlaceholder")}
            aria-label={t("filters.searchName")}
            title={t("filters.searchHint")}
            className="banks-filters__search-input min-h-7 pl-8 any-pointer-coarse:min-h-11"
            data-testid="banks-filters__name"
          />
        </div>
        <Button
          type="button"
          ref={toggleRef}
          variant="outline"
          size="sm"
          onClick={() => setOpen((prev) => !prev)}
          aria-expanded={open}
          aria-controls={panelId}
          aria-label={toggleLabel}
          title={toggleLabel}
          className="banks-filters__toggle order-2 h-auto min-h-7 w-full sm:order-3 sm:w-auto any-pointer-coarse:min-h-11"
          data-testid="banks-filters__toggle"
          data-icon="inline-start"
        >
          <SlidersHorizontal className="size-3.5" aria-hidden="true" />
          <span>{t("filters.toggle")}</span>
          {hasActive ? (
            <span
              className="banks-filters__count bg-primary text-primary-foreground ml-1 inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-xs font-medium"
              aria-hidden="true"
              data-testid="banks-filters__count"
            >
              {activeCount}
            </span>
          ) : null}
        </Button>
      </div>

      {canReset ? (
        <BanksActiveFilters chips={chips} onRemove={handleRemoveChip} onClearAll={handleClearAll} />
      ) : null}

      {/*
        Animated expand/collapse via the grid-rows 0fr→1fr trick. INVARIANT:
        keep all box-model (padding / border / margin) on `__panel-fields`,
        never on this outer section or `__panel-inner`. The collapsed panel
        must render at zero height so the e2e `toBeHidden()` assertions hold.
      */}
      <section
        id={panelId}
        aria-label={t("filters.fields")}
        aria-hidden={!open}
        inert={open ? undefined : true}
        className="banks-filters__panel grid transition-[grid-template-rows] duration-200 ease-out"
        style={{ gridTemplateRows: open ? "1fr" : "0fr" }}
        data-testid="banks-filters__panel"
      >
        <div className="banks-filters__panel-inner overflow-hidden">
          <div className="banks-filters__panel-fields border-border bg-muted/20 mt-3 rounded-md border p-3 sm:p-4">
            <div className="banks-filters__grid grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
              <FormField name="banks-filters-short-name" label={t("fields.code")}>
                <Input
                  type="text"
                  value={shortNameInput}
                  onChange={updateText("shortName")}
                  placeholder={t("filters.codePlaceholder")}
                  data-testid="banks-filters__short-name"
                />
              </FormField>
              <DatePickerField
                name="banks-filters-created-from"
                label={t("filters.createdFrom")}
                value={filter.createdFrom}
                onChange={updateDate("createdFrom")}
                max={filter.createdTo || undefined}
                testId="banks-filters__created-from"
              />
              <DatePickerField
                name="banks-filters-created-to"
                label={t("filters.createdTo")}
                value={filter.createdTo}
                onChange={updateDate("createdTo")}
                min={filter.createdFrom || undefined}
                testId="banks-filters__created-to"
              />
            </div>

            <div
              className="banks-filters__sort mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2"
              data-testid="banks-filters__sort"
            >
              <FormField name="banks-filters-sort-by" label={t("filters.sortBy")}>
                <select
                  className={selectClassName}
                  value={sortColumnValue}
                  onChange={handleSortColumnChange}
                  aria-label={t("filters.sortBy")}
                  title={t("filters.sortBy")}
                  data-testid="banks-filters__sort-by"
                >
                  <option value={NONE_SORT_VALUE}>{t("filters.sortNone")}</option>
                  {BANKS_SORTABLE_COLUMNS.map((column) => (
                    <option key={column} value={column}>
                      {columnLabels[column]}
                    </option>
                  ))}
                </select>
              </FormField>
              <FormField name="banks-filters-sort-direction" label={t("filters.direction")}>
                <select
                  className={selectClassName}
                  value={sortDirectionValue}
                  onChange={handleSortDirectionChange}
                  disabled={sortDirectionDisabled}
                  aria-label={t("filters.directionName")}
                  title={t("filters.directionName")}
                  data-testid="banks-filters__sort-direction"
                >
                  <option value={SortDirection.ASC}>{t("filters.ascending")}</option>
                  <option value={SortDirection.DESC}>{t("filters.descending")}</option>
                </select>
              </FormField>
            </div>
          </div>
        </div>
      </section>
    </section>
  );
}
