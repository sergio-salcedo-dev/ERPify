import { describe, expect, it } from "vitest";
import { renderHookWithIntl } from "../../../_intl";
import type { FilterChipDescriptor } from "@/app/backoffice/banks/_lib/banksFilterSort";
import { useBankFilterChipLabel } from "@/app/backoffice/banks/_lib/useBankFilterChipLabel";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";

function labelOf(chip: FilterChipDescriptor, locale: Locale): string {
  return renderHookWithIntl(() => useBankFilterChipLabel(), locale).result.current(chip);
}

const FIRST = new Date(2026, 5, 1);
const LAST = new Date(2026, 5, 30);

describe("useBankFilterChipLabel", () => {
  it.each<[string, FilterChipDescriptor, string, string]>([
    ["the name", { key: "name", value: "Acme" }, "Name: Acme", "Nombre: Acme"],
    ["the code", { key: "shortName", value: "ACM" }, "Code: ACM", "Código: ACM"],
    [
      "a creation range",
      { key: "created", from: FIRST, to: LAST },
      "Created: 01/06/2026 – 30/06/2026",
      "Creado: 01/06/2026 – 30/06/2026",
    ],
    [
      "an open end",
      { key: "created", from: FIRST, to: null },
      "Created after: 01/06/2026",
      "Creado desde: 01/06/2026",
    ],
    [
      "an open start",
      { key: "created", from: null, to: LAST },
      "Created before: 30/06/2026",
      "Creado hasta: 30/06/2026",
    ],
    [
      "a drifted sort",
      { key: "sort", sort: { columnId: "createdAt", direction: SortDirection.DESC } },
      "Sorted: Created ↓",
      "Orden: Creado ↓",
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
