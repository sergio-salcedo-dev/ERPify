import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { DateFnsDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/DateFnsDateTimeProvider";
import { Locale } from "@/context/shared/i18n/domain/Locale";

const SECOND = 1_000;
const MINUTE = 60 * SECOND;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

/** What the date column of a table holds on one line in both languages, counted in characters. */
const LONGEST_PHRASE = 15;

/** Midday in Madrid on the day its clocks go back, whose previous 24 hours do not make a calendar day. */
const CLOCK_CHANGE_DAY = "2026-10-25T12:00:00.000Z";

const en = new DateFnsDateTimeProvider(Locale.EN);
const es = new DateFnsDateTimeProvider(Locale.ES);

function at(age: number): string {
  return new Date(Date.now() - age).toISOString();
}

describe("DateFnsDateTimeProvider — short relative time", () => {
  beforeEach(() => {
    vi.useFakeTimers({ now: new Date("2026-06-01T12:00:00.000Z") });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllEnvs();
  });

  it.each([
    [0, "now", "ahora"],
    [59 * SECOND, "now", "ahora"],
    [MINUTE, "1 minute ago", "hace 1 minuto"],
    [59 * MINUTE + 59 * SECOND, "59 minutes ago", "hace 59 minutos"],
    [23 * HOUR + 59 * MINUTE, "23 hours ago", "hace 23 horas"],
    [47 * HOUR, "1 day ago", "hace 1 día"],
    [45 * DAY, "1 month ago", "hace 1 mes"],
    [320 * DAY, "10 months ago", "hace 10 meses"],
    [700 * DAY, "1 year ago", "hace 1 año"],
  ])("writes an age of %i ms as whole elapsed units, without a hedge", (age, english, spanish) => {
    expect(en.formatIsoToShortRelative(at(age))).toBe(english);
    expect(es.formatIsoToShortRelative(at(age))).toBe(spanish);
  });

  it("reads a clock a few seconds behind the server as now, and a later instant as future", () => {
    expect(es.formatIsoToShortRelative(at(-5 * SECOND))).toBe("ahora");
    expect(es.formatIsoToShortRelative(at(-3 * DAY))).toBe("en 3 días");
  });

  it.each(["2026-06-01T12:00:00.000Z", CLOCK_CHANGE_DAY, "2026-03-29T12:00:00.000Z"])(
    "at %s, never writes a phrase longer than its column holds nor a count of zero, up to ten years",
    (now) => {
      vi.stubEnv("TZ", "Europe/Madrid");
      vi.setSystemTime(new Date(now));
      const wrong = new Set<string>();
      for (let age = 0; age < 3_650 * DAY; age += age < 3 * DAY ? MINUTE : 6 * HOUR) {
        for (const provider of [en, es]) {
          for (const instant of [age, -age]) {
            const phrase = provider.formatIsoToShortRelative(at(instant));
            if (phrase.length > LONGEST_PHRASE || /\b0\b/.test(phrase)) wrong.add(phrase);
          }
        }
      }
      expect([...wrong]).toEqual([]);
    },
  );

  it("counts hours through the 25-hour day of the autumn clock change", () => {
    vi.stubEnv("TZ", "Europe/Madrid");
    vi.setSystemTime(new Date(CLOCK_CHANGE_DAY));
    const age = 24 * HOUR + 30 * MINUTE;

    expect(new Date(CLOCK_CHANGE_DAY).getHours()).toBe(13);
    expect(es.formatIsoToShortRelative(at(age))).toBe("hace 24 horas");
    expect(en.formatIsoToShortRelative(at(age))).toBe("24 hours ago");
    expect(es.formatIsoToShortRelative(at(25 * HOUR))).toBe("hace 1 día");

    vi.setSystemTime(new Date("2026-10-24T12:00:00.000Z"));
    expect(es.formatIsoToShortRelative(at(-age))).toBe("en 24 horas");
  });

  it("returns the raw input back on unparseable values", () => {
    expect(es.formatIsoToShortRelative("not-a-date")).toBe("not-a-date");
  });
});
