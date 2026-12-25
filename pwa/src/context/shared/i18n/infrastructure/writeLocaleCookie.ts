import { LOCALE_COOKIE, parseLocale } from "../domain/Locale";

const ONE_YEAR_SECONDS = 31_536_000;

/**
 * Remembers the language chosen on this browser, for the server to resolve the next request with. The
 * candidate passes the same allowlist the server reads it back through, so nothing but a supported token
 * is ever spliced into the cookie string; anything else writes nothing and answers `false`.
 *
 * Not `HttpOnly` because the browser is its writer, and it is a choice rather than a credential.
 */
export function writeLocaleCookie(candidate: unknown): boolean {
  const locale = parseLocale(candidate);
  if (locale === null) return false;
  document.cookie = `${LOCALE_COOKIE}=${locale}; Path=/; Max-Age=${ONE_YEAR_SECONDS}; SameSite=Lax; Secure`;
  return true;
}
