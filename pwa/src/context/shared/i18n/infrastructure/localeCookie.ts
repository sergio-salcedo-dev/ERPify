import { LOCALE_COOKIE, parseLocale, type Locale } from "../domain/Locale";

const ONE_YEAR_SECONDS = 31_536_000;

/** The language chosen on this browser, or `null` when none is stored or what is stored is not one. */
export function readLocaleCookie(): Locale | null {
  const prefix = `${LOCALE_COOKIE}=`;
  const pair = document.cookie.split("; ").find((cookie) => cookie.startsWith(prefix));
  return parseLocale(pair?.slice(prefix.length));
}

/**
 * Remembers the language chosen on this browser, for the server to resolve the next request with. The
 * candidate passes the same allowlist the server reads it back through, so nothing but a supported token
 * is ever spliced into the cookie string.
 *
 * Answers whether the browser now holds the choice. A browser that refuses the cookie does so in silence,
 * so the answer is what is read back and not that the write was attempted.
 *
 * Not `HttpOnly` because the browser is its writer, and it is a choice rather than a credential.
 */
export function writeLocaleCookie(candidate: unknown): boolean {
  const locale = parseLocale(candidate);
  if (locale === null) return false;
  document.cookie = `${LOCALE_COOKIE}=${locale}; Path=/; Max-Age=${ONE_YEAR_SECONDS}; SameSite=Lax; Secure`;
  return readLocaleCookie() === locale;
}
