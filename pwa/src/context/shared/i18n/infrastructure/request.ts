import { cookies, headers } from "next/headers";
import { getRequestConfig } from "next-intl/server";
import { LOCALE_COOKIE } from "../domain/Locale";
import { installationDefaultLocale, resolveLocale } from "../domain/resolveLocale";
import { CATALOGUES } from "./catalogues";

/**
 * Resolves the language of a page request, once, on the server. The document's `lang`, the messages the
 * server renders and the ones handed to the client provider all come from this one answer, so the first
 * paint and hydration cannot disagree about the language.
 *
 * `APP_DEFAULT_LOCALE` is read per request rather than inlined at build: it is the installation's setting,
 * so the image stays the same across installations.
 */
export default getRequestConfig(async () => {
  const [cookieStore, headerStore] = await Promise.all([cookies(), headers()]);
  const locale = resolveLocale({
    cookie: cookieStore.get(LOCALE_COOKIE)?.value,
    acceptLanguage: headerStore.get("accept-language"),
    installationDefault: installationDefaultLocale(process.env.APP_DEFAULT_LOCALE),
  });

  return { locale, messages: CATALOGUES[locale] };
});
