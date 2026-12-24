/**
 * The languages the application speaks. The set is closed: a value arriving from a cookie, a header or any
 * other input is a candidate until {@link parseLocale} admits it, and only an admitted value may reach the
 * document's `lang`, a catalogue lookup or a response.
 */
export const Locale = {
  EN: "en",
  ES: "es",
} as const;
export type Locale = (typeof Locale)[keyof typeof Locale];

export const SUPPORTED_LOCALES: readonly Locale[] = Object.values(Locale);

/** Cookie holding the language a person chose on this browser. Its value is one of {@link SUPPORTED_LOCALES}. */
export const LOCALE_COOKIE = "erpify-locale";

/**
 * Admits a candidate only when it is exactly one of the supported tokens. No trimming, no case folding and
 * no prefix match: `"ES"`, `" es"` and `"es-ES"` are not what this application writes, so they are not what
 * it reads back.
 */
export function parseLocale(candidate: unknown): Locale | null {
  return SUPPORTED_LOCALES.find((locale) => locale === candidate) ?? null;
}
