import { cookies, headers } from "next/headers";
import { getRequestConfig } from "next-intl/server";
import { LOCALE_COOKIE, parseLocale, type Locale } from "../domain/Locale";
import { installationDefaultLocale, resolveLocale } from "../domain/resolveLocale";
import { CATALOGUES } from "./catalogues";

/**
 * `APP_DEFAULT_LOCALE` is read per request rather than inlined at build: it is the installation's setting,
 * so the image stays the same across installations.
 */
async function requestLocale(): Promise<Locale> {
  const [cookieStore, headerStore] = await Promise.all([cookies(), headers()]);
  return resolveLocale({
    cookie: cookieStore.get(LOCALE_COOKIE)?.value,
    acceptLanguage: headerStore.get("accept-language"),
    installationDefault: installationDefaultLocale(process.env.APP_DEFAULT_LOCALE),
  });
}

/**
 * Resolves the language of a page request, once, on the server. The document's `lang`, the messages the
 * server renders and the ones handed to the client provider all come from this one answer, so the first
 * paint and hydration cannot disagree about the language.
 *
 * `locale` is what a caller names explicitly (`getTranslations({ locale })`): it speaks for that call and
 * is admitted through the same allowlist, so one naming no supported language gets the request's.
 */
export default getRequestConfig(async ({ locale: named }) => {
  const locale = parseLocale(named) ?? (await requestLocale());

  return { locale, messages: CATALOGUES[locale] };
});
