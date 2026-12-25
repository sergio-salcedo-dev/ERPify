import { Locale, parseLocale } from "./Locale";
import { negotiateLocale } from "./negotiateLocale";

interface LocaleSources {
  /** The raw value of the locale cookie, as the request carried it. */
  cookie: string | null | undefined;
  /** The raw `Accept-Language` header, as the request carried it. */
  acceptLanguage: string | null | undefined;
  installationDefault: Locale;
}

/**
 * The language a page request is answered in: the choice stored on this browser, else the language the
 * browser asks for, else the installation's. Cookie and header are client-controlled, so each is read
 * through the allowlist and one that names no supported language is passed over, never repaired.
 */
export function resolveLocale({
  cookie,
  acceptLanguage,
  installationDefault,
}: Readonly<LocaleSources>): Locale {
  return parseLocale(cookie) ?? negotiateLocale(acceptLanguage) ?? installationDefault;
}

/**
 * The installation's language, read from its deploy-time setting. An installation that sets nothing, or
 * sets something outside the allowlist, speaks Spanish: the product serves Spanish construction companies.
 */
export function installationDefaultLocale(setting: string | undefined): Locale {
  return parseLocale(setting) ?? Locale.ES;
}
