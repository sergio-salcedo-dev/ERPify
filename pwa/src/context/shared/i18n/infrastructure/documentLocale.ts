import { parseLocale, type Locale } from "../domain/Locale";

/**
 * The language the page on screen is written in, for code that runs outside the render and has no provider to
 * ask. `null` where there is no document, and when the document declares a language this application does not speak.
 */
export function documentLocale(): Locale | null {
  return typeof document === "undefined" ? null : parseLocale(document.documentElement.lang);
}
