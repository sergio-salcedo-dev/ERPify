import { describe, expect, it } from "vitest";
import { renderHookWithIntl } from "../../../_intl";
import type { FilterChipDescriptor } from "@/app/backoffice/bank-accounts/_lib/bankAccountsFilterSort";
import { useBankAccountFilterChipLabel } from "@/app/backoffice/bank-accounts/_lib/useBankAccountFilterChipLabel";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";

function labelOf(chip: FilterChipDescriptor, locale: Locale): string {
  return renderHookWithIntl(() => useBankAccountFilterChipLabel(), locale).result.current(chip);
}

describe("useBankAccountFilterChipLabel", () => {
  it.each<[string, FilterChipDescriptor, string, string]>([
    ["the holder", { key: "holderName", value: "Alice" }, "Holder: Alice", "Titular: Alice"],
    ["the alias", { key: "alias", value: "Payroll" }, "Alias: Payroll", "Alias: Payroll"],
    ["the bank", { key: "bank", value: "Acme" }, "Bank: Acme", "Banco: Acme"],
    [
      "a drifted sort",
      { key: "sort", sort: { columnId: "createdAt", direction: SortDirection.DESC } },
      "Sorted: Created ↓",
      "Orden: Creada ↓",
    ],
    [
      "a column it does not know",
      { key: "sort", sort: { columnId: "mystery", direction: SortDirection.ASC } },
      "Sorted: mystery ↑",
      "Orden: mystery ↑",
    ],
    ["no sort", { key: "sort", sort: null }, "Unsorted", "Sin orden"],
  ])("puts %s into the reader's words", (_case, chip, english, spanish) => {
    expect(labelOf(chip, Locale.EN)).toBe(english);
    expect(labelOf(chip, Locale.ES)).toBe(spanish);
  });
});
