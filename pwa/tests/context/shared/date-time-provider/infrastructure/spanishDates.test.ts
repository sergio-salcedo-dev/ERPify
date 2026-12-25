import { describe, expect, it } from "vitest";
import type { DateTimeProvider } from "@/context/shared/date-time-provider/domain/DateTimeProvider";
import { DateFnsDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/DateFnsDateTimeProvider";
import { Locale } from "@/context/shared/i18n/domain/Locale";

const en: DateTimeProvider = new DateFnsDateTimeProvider(Locale.EN);
const es: DateTimeProvider = new DateFnsDateTimeProvider(Locale.ES);

describe("DateFnsDateTimeProvider in Spanish", () => {
  const christmasEve = new Date(2026, 11, 24, 9, 5, 7, 8);

  it("writes dates and times day first and in 24 hours, as English does", () => {
    expect(es.formatToDate(christmasEve)).toBe("24/12/2026");
    expect(es.formatToDisplay(christmasEve)).toBe("24/12/2026, 09:05:07");
    expect(es.formatIsoToLocalTimeOfDay(christmasEve.toISOString())).toBe("09:05:07.008");
    expect(es.formatToDisplay(christmasEve)).toBe(en.formatToDisplay(christmasEve));
  });

  it("writes the month of a long date in Spanish", () => {
    expect(es.formatIsoToLongDate(christmasEve.toISOString())).toBe("24 de diciembre de 2026");
    expect(en.formatIsoToLongDate(christmasEve.toISOString())).toBe("24 December 2026");
  });

  it("writes a relative distance in Spanish, past and future", () => {
    const base = new Date("2026-06-01T12:00:00.000Z");
    expect(es.formatToRelative(new Date("2026-05-30T12:00:00.000Z"), base)).toBe("hace 2 días");
    expect(es.formatToRelative(new Date("2026-06-04T12:00:00.000Z"), base)).toBe("en 3 días");
  });

  it("names the typed format by its Spanish initials and still parses what is typed", () => {
    expect(es.dateInputHint()).toBe("dd/mm/aaaa");
    expect(en.dateInputHint()).toBe("dd/mm/yyyy");
    expect(es.parseDdMmYyyy("24/12/2026")).toEqual(new Date(2026, 11, 24));
  });

  it("writes the same machine value and returns what it cannot read, whatever the language", () => {
    expect(es.formatToISO(christmasEve)).toBe(en.formatToISO(christmasEve));
    expect(es.formatIsoToLocalDateTime("not-a-date")).toBe("not-a-date");
  });
});
