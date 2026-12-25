import { Locale } from "./Locale";

/**
 * The regional conventions each language's dates, numbers and money are written in. A language does not
 * settle them (American and British English disagree on the order of a date), so each one names a region:
 * both write the day first and the time in 24 hours.
 */
export const FORMATTING_LOCALES = {
  [Locale.EN]: "en-GB",
  [Locale.ES]: "es-ES",
} as const satisfies Record<Locale, string>;
